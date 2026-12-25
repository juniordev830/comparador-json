<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/JsonInspector.php';

use GX\JsonTools\JsonInspector;

function usage(): string
{
    return implode("\n", [
        'Uso:',
        '  php cli/inspect.php antes.json depois.json [opções]',
        '  Use --stdin no lugar de apenas um dos arquivos para ler a entrada padrão.',
        '',
        'Opções:',
        '  --array-mode=atomic  Arrays são substituídos como um único valor (padrão)',
        '  --array-mode=index   Arrays comparados por posição',
        '  --format=json        Saída JSON (padrão)',
        '  --format=text        Relatório legível no terminal',
        '  --format=csv         CSV para importar em planilhas',
        '  --path=/a/b          Filtrar diferenças registradas neste JSON Pointer',
        '  --compare-at=/a/b    Comparar diretamente os valores neste JSON Pointer',
        '  --ignore-path=/a/b   Ignorar mudanças nesta subárvore (repetível)',
        '  --op=add,remove       Filtrar por uma ou mais operações (add, remove, replace)',
        '  --summary            Resumo em JSON com contagens e caminhos',
        '  --paths-only        Só operações e caminhos nos formatos JSON, texto e CSV',
        '  --summary-counts     Resumo em JSON só com contagens',
        '  --check              Só retorna o status, sem imprimir relatório',
        '  --fail-on-diff       Código de saída 1 quando houver diferenças',
        '  --help               Exibe esta ajuda',
        '',
        'Arquivos de entrada devem ter até 2 MB e são apenas lidos.',
        'Nenhuma alteração é aplicada aos documentos.',
        '',
    ]);
}

function readOperand(string $path): mixed
{
    if ($path !== '--stdin') {
        return JsonInspector::read($path);
    }

    // Read one extra byte so decode can tell a full-size input from truncation.
    $data = stream_get_contents(STDIN, JsonInspector::MAX_BYTES + 1);
    if ($data === false) {
        throw new RuntimeException('Falha ao ler entrada padrão.');
    }
    return JsonInspector::decode($data);
}

function run(array $args): int
{
    if ($args === [] || in_array('--help', $args, true)) {
        echo usage();
        return $args === [] ? 2 : 0;
    }
    if (count($args) < 2) {
        throw new InvalidArgumentException('Informe dois arquivos JSON. Use --help.');
    }
    [$beforePath, $afterPath] = array_slice($args, 0, 2);
    foreach ([$beforePath, $afterPath] as $path) {
        if ($path !== '--stdin' && str_starts_with($path, '--')) {
            throw new InvalidArgumentException('Os dois primeiros argumentos devem ser arquivos ou --stdin.');
        }
    }
    if ($beforePath === '--stdin' && $afterPath === '--stdin') {
        throw new InvalidArgumentException('Informe --stdin apenas uma vez.');
    }

    $arrayMode = 'atomic';
    $format = 'json';
    $prefix = null;
    $compareAt = null;
    $ignoredPaths = [];
    $operations = [];
    $pathsOnly = false;
    $summary = false;
    $summaryCounts = false;
    $failOnDiff = false;
    $check = false;
    $singleValueOptions = ['--array-mode', '--format', '--path', '--compare-at', '--op'];
    $seenOptions = [];

    foreach (array_slice($args, 2) as $flag) {
        [$option] = explode('=', $flag, 2);
        if (in_array($option, $singleValueOptions, true)) {
            if (isset($seenOptions[$option])) {
                throw new InvalidArgumentException($option . ' só pode ser informado uma vez.');
            }
            $seenOptions[$option] = true;
        }
        if (str_starts_with($flag, '--array-mode=')) {
            $arrayMode = substr($flag, strlen('--array-mode='));
        } elseif (str_starts_with($flag, '--format=')) {
            $format = substr($flag, strlen('--format='));
        } elseif (str_starts_with($flag, '--path=')) {
            $prefix = substr($flag, strlen('--path='));
        } elseif (str_starts_with($flag, '--compare-at=')) {
            $compareAt = substr($flag, strlen('--compare-at='));
        } elseif (str_starts_with($flag, '--ignore-path=')) {
            $ignoredPaths[] = substr($flag, strlen('--ignore-path='));
        } elseif (str_starts_with($flag, '--op=')) {
            $operations = explode(',', substr($flag, strlen('--op=')));
        } elseif ($flag === '--paths-only') {
            $pathsOnly = true;
        } elseif ($flag === '--summary') {
            $summary = true;
        } elseif ($flag === '--summary-counts') {
            $summaryCounts = true;
        } elseif ($flag === '--check') {
            $check = true;
        } elseif ($flag === '--fail-on-diff') {
            $failOnDiff = true;
        } else {
            throw new InvalidArgumentException('Opção desconhecida. Use --help.');
        }
    }

    if (!in_array($format, ['json', 'text', 'csv'], true)) {
        throw new InvalidArgumentException('Formato inválido.');
    }
    if (array_diff($operations, ['add', 'remove', 'replace']) !== []
        || count($operations) !== count(array_unique($operations))) {
        throw new InvalidArgumentException('Operação inválida: use add, remove ou replace, separados por vírgula, sem repetir.');
    }
    if ($check && ($pathsOnly || $summary || $summaryCounts || isset($seenOptions['--format']))) {
        throw new InvalidArgumentException('--check é incompatível com resumos, --paths-only e --format.');
    }
    if ($pathsOnly && ($summary || $summaryCounts)) {
        throw new InvalidArgumentException('--paths-only é incompatível com resumos.');
    }
    if ($summaryCounts && ($summary || $format !== 'json')) {
        throw new InvalidArgumentException('--summary-counts é incompatível com --summary e formatos não JSON.');
    }
    if ($compareAt !== null && $prefix !== null) {
        throw new InvalidArgumentException('--compare-at é incompatível com --path.');
    }
    // Diagnose option syntax before opening files or waiting for stdin.
    if (!in_array($arrayMode, ['atomic', 'index'], true)) {
        throw new InvalidArgumentException('Modo de comparação inválido.');
    }
    if (count($ignoredPaths) > 100) {
        throw new InvalidArgumentException('Informe até 100 caminhos ignorados.');
    }
    foreach ([$compareAt ?? $prefix ?? '', ...$ignoredPaths] as $pointer) {
        JsonInspector::segments($pointer);
    }
    $before = readOperand($beforePath);
    $after = readOperand($afterPath);
    $changes = $compareAt === null
        ? JsonInspector::filter(JsonInspector::compare($before, $after, $arrayMode), $prefix ?? '')
        : JsonInspector::compareAt($before, $after, $compareAt, $arrayMode);
    $changes = JsonInspector::exclude($changes, $ignoredPaths);
    if ($operations !== []) {
        $changes = array_values(array_filter(
            $changes, static fn (array $change): bool => in_array($change['op'], $operations, true)
        ));
    }

    if ($check) {
        return $changes !== [] ? 1 : 0;
    }

    if ($pathsOnly && $format !== 'csv') {
        $changes = array_map(
            static fn (array $change): array => ['op' => $change['op'], 'path' => $change['path']],
            $changes
        );
    }

    if ($summary || $summaryCounts) {
        $report = JsonInspector::summary($changes);
        if ($summaryCounts) {
            unset($report['paths']);
        }
        echo json_encode(
            $report,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        ) . "\n";
    } elseif ($format === 'text') {
        echo JsonInspector::asText($changes);
    } elseif ($format === 'csv') {
        echo JsonInspector::asCsv($changes, $pathsOnly);
    } else {
        echo json_encode(
            $changes,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE |
            JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
        ) . "\n";
    }

    return $failOnDiff && $changes !== [] ? 1 : 0;
}

try {
    exit(run(array_slice($argv, 1)));
} catch (Throwable $error) {
    fwrite(STDERR, 'Erro: ' . $error->getMessage() . "\n");
    exit(2);
}
