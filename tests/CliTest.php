<?php
declare(strict_types=1);

$directory = sys_get_temp_dir() . '/gx-json-cli-' . bin2hex(random_bytes(6));
if (!mkdir($directory, 0700, true)) {
    throw new RuntimeException('Pasta temporária indisponível');
}

function runCli(array $arguments, string $script = "/cli/inspect.php", ?string $inputPath = null): array
{
    global $directory;
    $command = array_merge(
        [PHP_BINARY, dirname(__DIR__) . $script],
        $arguments
    );
    $pipes = [];
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    if ($inputPath !== null) {
        $descriptors[0] = ['file', $inputPath, 'r'];
    }
    $process = proc_open(
        $command,
        $descriptors,
        $pipes,
        $directory
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Falha ao executar CLI');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
}

$cliChecks = 0;
function cliAssert(bool $condition, string $message): void
{
    global $cliChecks;
    $cliChecks++;
    if (!$condition) {
        throw new RuntimeException('Teste CLI: ' . $message);
    }
}

try {
    $old = $directory . '/antes.json';
    $new = $directory . '/depois.json';

    $legacyArray = '{"items":[{"tag":"a","score":1},{"tag":"b"}]}';
    foreach ([
        '{"items":[{"score":1,"tag":"a"},{"tag":"b"}]}' => [],
        '{"items":[{"score":1.0,"tag":"a"},{"tag":"b"}]}' =>
            [['op' => 'replace', 'path' => '/items',
                'old' => [['tag' => 'a', 'score' => 1], ['tag' => 'b']],
                'value' => [['score' => 1.0, 'tag' => 'a'], ['tag' => 'b']]]],
        '{"items":[{"tag":"b"},{"tag":"a","score":1}]}' =>
            [['op' => 'replace', 'path' => '/items',
                'old' => [['tag' => 'a', 'score' => 1], ['tag' => 'b']],
                'value' => [['tag' => 'b'], ['tag' => 'a', 'score' => 1]]]],
    ] as $variant => $expected) {
        file_put_contents($old, $legacyArray);
        file_put_contents($new, $variant);
        [$status, $output, $error] = runCli([$old, $new], '/main.php');
        cliAssert($status === 0 && $error === '' &&
            json_decode($output, true, 32, JSON_THROW_ON_ERROR) === $expected,
            'legacy arrays compare structurally: ' . $variant);
        cliAssert(file_get_contents($old) === $legacyArray && file_get_contents($new) === $variant,
            'legacy CLI leaves both operands unchanged');
    }

    $deepArray = str_repeat('[', 80) . '{"a":1,"b":2}' . str_repeat(']', 80);
    file_put_contents($old, $deepArray);
    file_put_contents($new, str_replace('{"a":1,"b":2}', '{"b":2,"a":1}', $deepArray));
    [$status, $output, $error] = runCli([$old, $new], '/main.php');
    cliAssert($status === 0 && $error === '' && json_decode($output, true) === [],
        'legacy structural comparisons keep the existing depth budget');

    file_put_contents($old, '{"team":{"name":"Ana","skills":["PHP"]}}');
    file_put_contents($new, '{"team":{"name":"Bruno","skills":["PHP","SQL"]}}');

    [$status, $output] = runCli([$old, $new]);
    cliAssert($status === 0, 'default JSON output should succeed');
    $differences = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
    cliAssert(count($differences) === 2, 'expected two changes');
    cliAssert($differences[0]['path'] === '/team/name', 'name path');
    cliAssert($differences[1]['path'] === '/team/skills', 'atomic list path');

    [$status, $output] = runCli([$old, $new, '--array-mode=index']);
    $differences = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
    cliAssert($differences[1]['path'] === '/team/skills/1', 'array index path');

    [$status, $output, $error] = runCli([$old, $new, '--array-mode=index',
        '--op=add', '--summary-counts', '--fail-on-diff']);
    cliAssert($status === 1 && $error === '' && json_decode($output, true) ===
        ['total' => 1, 'add' => 1, 'remove' => 0, 'replace' => 0],
        'operation filter applies to counts and exit code');
    [$status, $output] = runCli([$old, $new, '--op=remove', '--fail-on-diff']);
    cliAssert($status === 0 && json_decode($output, true) === [],
        'unmatched operations do not trigger fail-on-diff');
    [$status, $output] = runCli([$old, $new, '--op=replace', '--format=text']);
    cliAssert($status === 0 && str_contains($output, '/team/name'), 'text honors operation filter');
    [$status, $output] = runCli([$old, $new, '--array-mode=index',
        '--op=add', '--ignore-path=/team/skills', '--fail-on-diff']);
    cliAssert($status === 0 && json_decode($output, true) === [],
        'operation and ignore filters compose');
    file_put_contents($directory . '/schema-old.json', '{"aRemoved":1,"bKept":1}');
    file_put_contents($directory . '/schema-new.json', '{"bKept":2,"zAdded":3}');
    $schema = [$directory . '/schema-old.json', $directory . '/schema-new.json'];
    [$status, $output, $error] = runCli([...$schema, '--op=add,remove', '--paths-only']);
    cliAssert($status === 0 && $error === '' && json_decode($output, true) === [
        ['op' => 'remove', 'path' => '/aRemoved'],
        ['op' => 'add', 'path' => '/zAdded'],
    ], 'multiple operations omit replacements and preserve comparison order');
    [$status, $output, $error] = runCli([...$schema, '--op=remove,add', '--check',
        '--ignore-path=/aRemoved', '--ignore-path=/zAdded']);
    cliAssert($status === 0 && $output === '' && $error === '',
        'check uses the same operation set and path exclusions');
    foreach ([['--op='], ['--op=move'], ['--op=add,'], ['--op=add,add'], ['--op=add,move'], ['--op=add', '--op=replace']] as $ops) {
        [$status, $output, $error] = runCli([$old, $new, ...$ops]);
        cliAssert($status === 2 && $output === '' && $error !== '', 'invalid operation option rejected');
    }

    [$status, $output] = runCli([$old, $new, '--path=/team/name', '--summary']);
    $stats = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
    cliAssert($stats['total'] === 1, 'path filtering');

    [$status, $output] = runCli([$old, $new, '--ignore-path=/team/name', '--summary']);
    $stats = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
    cliAssert($status === 0 && $stats['total'] === 1 &&
        $stats['paths'] === ['/team/skills'], 'ignore specified JSON Pointer subtree');

    [$status, $output, $error] = runCli([$old, $new, '--array-mode=index',
        '--summary-counts', '--fail-on-diff']);
    cliAssert($status === 1 && $error === '' && json_decode($output, true, 32, JSON_THROW_ON_ERROR) ===
        ['total' => 2, 'add' => 1, 'remove' => 0, 'replace' => 1],
        'counts-only report does not emit paths or values');

    [$status, $output] = runCli([$new, $old, '--array-mode=index',
        '--path=/team/skills', '--summary-counts', '--fail-on-diff']);
    cliAssert($status === 1 && json_decode($output, true, 32, JSON_THROW_ON_ERROR) ===
        ['total' => 1, 'add' => 0, 'remove' => 1, 'replace' => 0],
        'counts-only report uses the selected paths');

    [$status, $output] = runCli([$old, $new, '--ignore-path=/team', '--summary-counts', '--fail-on-diff']);
    cliAssert($status === 0 && json_decode($output, true, 32, JSON_THROW_ON_ERROR) ===
        ['total' => 0, 'add' => 0, 'remove' => 0, 'replace' => 0],
        'counts-only report treats filtered changes as equal');

    foreach (['--summary', '--format=csv'] as $conflictingOption) {
        [$status, $output, $error] = runCli([$old, $new, '--summary-counts', $conflictingOption]);
        cliAssert($status === 2 && $output === '' && str_contains($error, 'incompatível'),
            'counts-only rejects contradictory output settings');
    }

    [$status] = runCli([$old, $new, '--ignore-path=/team', '--fail-on-diff']);
    cliAssert($status === 0, 'excluded changes do not trigger fail-on-diff');

    [$status] = runCli([$old, $new, '--ignore-path=/team/name', '--ignore-path=/team/skills',
        '--fail-on-diff']);
    cliAssert($status === 0, 'multiple ignore paths');

    [$status] = runCli([$old, $new, '--ignore-path=/team/~2bad']);
    cliAssert($status === 2, 'invalid JSON Pointer escape is rejected');

    foreach ([
        ['--path=', '--path=/team/missing'],
        ['--array-mode=index', '--array-mode=atomic'],
        ['--format=json', '--format=csv'],
        ['--compare-at=/team/name', '--compare-at=/team/skills'],
    ] as [$first, $second]) {
        [$status, $output, $error] = runCli([$old, $new, $first, $second, '--fail-on-diff']);
        cliAssert($status === 2 && $output === '' &&
            str_contains($error, explode('=', $first, 2)[0] . ' só pode ser informado uma vez.'),
            'duplicated single-value option cannot silently replace the prior value: ' . $first);
    }

    $scopedOld = $directory . '/escopo-antes.json';
    $scopedNew = $directory . '/escopo-depois.json';
    file_put_contents($scopedOld, '{"grupo":[{"x":null,"irmao":1}]}');
    file_put_contents($scopedNew, '{"grupo":[{"x":4,"irmao":2},{"x":null}]}');
    [$status, $output] = runCli([$scopedOld, $scopedNew, '--compare-at=/grupo/0/x', '--fail-on-diff']);
    cliAssert($status === 1 && json_decode($output, true, 32, JSON_THROW_ON_ERROR) ===
        [['op' => 'replace', 'path' => '/grupo/0/x', 'old' => null, 'value' => 4]],
        'direct comparison reaches a child inside an atomic array');

    [$status, $output] = runCli([$scopedOld, $scopedNew, '--compare-at=/grupo/1/x']);
    cliAssert($status === 0 && json_decode($output, true, 32, JSON_THROW_ON_ERROR) ===
        [['op' => 'add', 'path' => '/grupo/1/x', 'value' => null]],
        'direct comparison distinguishes a missing path from an added null');

    [$status, $output] = runCli([$scopedNew, $scopedOld, '--compare-at=/grupo/1/x']);
    cliAssert($status === 0 && json_decode($output, true, 32, JSON_THROW_ON_ERROR) ===
        [['op' => 'remove', 'path' => '/grupo/1/x', 'old' => null]],
        'direct comparison distinguishes removed null from an absent path');

    [$status, $output] = runCli([$scopedOld, $scopedNew, '--compare-at=/grupo/0', '--format=text']);
    cliAssert($status === 0 && str_contains($output, 'REPLACE /grupo/0/x') &&
        str_contains($output, 'REPLACE /grupo/0/irmao'), 'nested paths remain absolute');

    [$status, $output] = runCli([$scopedOld, $scopedNew, '--compare-at=/grupo', '--array-mode=index']);
    cliAssert($status === 0 && array_column(json_decode($output, true, 32, JSON_THROW_ON_ERROR), 'path') ===
        ['/grupo/0/irmao', '/grupo/0/x', '/grupo/1'], 'direct selection keeps the selected array comparison mode');

    [$status, $output, $error] = runCli([$scopedOld, $scopedNew, '--compare-at=/grupo/01']);
    cliAssert($status === 2 && $output === '' && str_contains($error, 'Índice de array inválido'),
        'invalid array index syntax is not treated as a missing value');

    [$status, $output, $error] = runCli([$scopedOld, $scopedNew, '--compare-at=/grupo/' . PHP_INT_MAX . '0']);
    cliAssert($status === 2 && $output === '' && str_contains($error, 'ausente nos dois'),
        'an unrepresentable numeric index is missing, not truncated');

    [$status, $output] = runCli([$scopedOld, $scopedNew, '--compare-at=', '--summary-counts']);
    cliAssert($status === 0 && json_decode($output, true, 32, JSON_THROW_ON_ERROR)['total'] === 1,
        'empty direct comparison pointer selects the root');

    foreach ([
        ['--compare-at=/inexistente'],
        ['--compare-at=/grupo/~2'],
        ['--compare-at=/grupo', '--compare-at=/grupo/0'],
        ['--compare-at=/grupo', '--path=/grupo'],
        ['--compare-at=/grupo/1/x', '--array-mode=invalid'],
    ] as $flags) {
        [$status, $output, $error] = runCli([$scopedOld, $scopedNew, ...$flags]);
        cliAssert($status === 2 && $output === '' && $error !== '', 'invalid direct comparison rejects the command');
    }

    $pathsOld = $directory . '/paths-old.json';
    $pathsNew = $directory . '/paths-new.json';
    $rawOld = '{"perfil":{"nome":"Joana Antiga","rascunho":"Versão A","notas":"Remover depois"}}';
    $rawNew = '{"perfil":{"nome":"Joana Nova","rascunho":"Versão B","status":"Aprovado"}}';
    file_put_contents($pathsOld, $rawOld);
    file_put_contents($pathsNew, $rawNew);
    [$status, $output, $error] = runCli([
        $pathsOld, '--stdin', '--paths-only', '--path=/perfil',
        '--ignore-path=/perfil/rascunho', '--fail-on-diff',
    ], '/cli/inspect.php', $pathsNew);
    cliAssert($status === 1 && $error === '' && json_decode($output, true, 32, JSON_THROW_ON_ERROR) === [
        ['op' => 'replace', 'path' => '/perfil/nome'],
        ['op' => 'remove', 'path' => '/perfil/notas'],
        ['op' => 'add', 'path' => '/perfil/status'],
    ], 'paths-only emits only operations and paths after applying filters, including when piped');
    cliAssert(file_get_contents($pathsOld) === $rawOld && file_get_contents($pathsNew) === $rawNew,
        'paths-only leaves both inputs intact');

    [$status, $output] = runCli([$pathsOld, $pathsNew, '--paths-only', '--op=remove']);
    cliAssert($status === 0 && json_decode($output, true, 32, JSON_THROW_ON_ERROR) === [
        ['op' => 'remove', 'path' => '/perfil/notas'],
    ], 'paths-only applies the operation filter');

    [$status, $output] = runCli([$pathsOld, $pathsOld, '--paths-only', '--fail-on-diff']);
    cliAssert($status === 0 && trim($output) === '[]', 'paths-only returns an empty list for identical input');

    [$status, $output, $error] = runCli([
        $pathsOld, $pathsNew, '--paths-only', '--format=text',
        '--ignore-path=/perfil/rascunho', '--fail-on-diff',
    ]);
    cliAssert($status === 1 && $error === '' && $output ===
        "REPLACE /perfil/nome\nREMOVE /perfil/notas\nADD /perfil/status\n",
        'text paths-only keeps filtered operations and never prints values');
    [$status, $output, $error] = runCli([$pathsOld, $pathsOld, '--paths-only', '--format=text']);
    cliAssert($status === 0 && $error === '' && $output === "Nenhuma diferença encontrada.\n",
        'text paths-only keeps the usual empty result');
    [$status, $output, $error] = runCli([
        $pathsOld, $pathsNew, '--paths-only', '--format=csv',
        '--ignore-path=/perfil/rascunho', '--fail-on-diff',
    ]);
    cliAssert($status === 1 && $error === '' && $output ===
        "operacao,caminho\nreplace,/perfil/nome\nremove,/perfil/notas\nadd,/perfil/status\n",
        'CSV paths-only emits exactly two columns, respecting filters');
    [$status, $output, $error] = runCli([
        $pathsOld, $pathsOld, '--paths-only', '--format=csv', '--fail-on-diff',
    ]);
    cliAssert($status === 0 && $error === '' && $output === "operacao,caminho\n",
        'CSV paths-only without changes keeps the two-column header');
    foreach (['--summary', '--summary-counts'] as $other) {
        [$status, $output, $error] = runCli([$pathsOld, $pathsNew, '--paths-only', $other]);
        cliAssert($status === 2 && $output === '' && str_contains($error, 'incompatível'),
            'paths-only rejects conflicting formats without partial output: ' . $other);
    }

    [$status, $output] = runCli([$old, $new, '--format=text']);
    cliAssert(str_contains($output, 'REPLACE /team/name'), 'human readable output');

    [$status, $output] = runCli([$old, $new, '--format=csv']);
    cliAssert(str_contains($output, 'operacao,caminho'), 'csv output');

    [$status] = runCli([$old, $new, '--fail-on-diff']);
    cliAssert($status === 1, 'fail-on-diff signals changes');

    [$status] = runCli([$old, $old, '--fail-on-diff']);
    cliAssert($status === 0, 'identical input should pass');

    [$status] = runCli([$old, $new, '--format=yaml']);
    cliAssert($status === 2, 'unknown format should fail');

    [$status] = runCli([$old, $new, '--path=invalid']);
    cliAssert($status === 2, 'invalid path should fail');

    [$status] = runCli([$old, $new, '--nonexistent']);
    cliAssert($status === 2, 'unknown option should fail');

    [$status] = runCli(['--help']);
    cliAssert($status === 0, 'help should pass');
    $limit = $directory . '/limite.json';
    $payload = '{"a":1}';
    file_put_contents($limit, $payload . str_repeat(' ', 2_000_000 - strlen($payload)));
    [$status, $output] = runCli([$limit, $limit], '/main.php');
    cliAssert($status === 0 && trim($output) === '[]', 'legacy accepts a file at the byte limit');

    file_put_contents($limit, ' ', FILE_APPEND);
    [$status, $output, $error] = runCli([$limit, $limit], '/main.php');
    cliAssert($status === 2 && $output === '' && str_contains($error, '2 MB'),
        'legacy rejects a file above the byte limit');

    $nested = $directory . '/profundo.json';
    file_put_contents($nested, "\xEF\xBB\xBF" . str_repeat('[', 80) . '1' . str_repeat(']', 80));
    [$status, $output] = runCli([$nested, $nested], '/main.php');
    cliAssert($status === 0 && trim($output) === '[]', 'legacy preserves BOM and its original depth');

    // Duplicate members are an input error, never an apparently equal document.
    $ambiguous = $directory . '/ambiguous.json';
    $valid = $directory . '/valid.json';
    $rawAmbiguous = '{"private_marker":"FIRST","private_marker":"LAST"}';
    $rawValid = '{"private_marker":"LAST"}';
    file_put_contents($ambiguous, $rawAmbiguous);
    file_put_contents($valid, $rawValid);
    foreach ([
        [[$ambiguous, $valid], '/main.php', null],
        [[$valid, $ambiguous, '--check'], '/cli/inspect.php', null],
        [[$ambiguous, $valid, '--summary-counts'], '/cli/inspect.php', null],
        [[ $valid, '--stdin', '--format=csv'], '/cli/inspect.php', $ambiguous],
    ] as [$arguments, $script, $input]) {
        [$status, $output, $error] = runCli($arguments, $script, $input);
        cliAssert($status === 2 && $output === '' &&
            str_contains($error, 'Chave JSON duplicada') &&
            !str_contains($error, 'private_marker') &&
            !str_contains($error, 'FIRST') && !str_contains($error, 'LAST'),
            'duplicate member fails before any report and without echoing data');
        cliAssert(file_get_contents($ambiguous) === $rawAmbiguous &&
            file_get_contents($valid) === $rawValid, 'duplicate rejection leaves both inputs intact');
    }

    $outOfRange = $directory . '/fora-do-intervalo.json';
    file_put_contents($outOfRange, '{"measurements":[1e400]}');
    foreach ([[], ['--summary'], ['--summary-counts'], ['--format=text'], ['--format=csv']] as $flags) {
        [$status, $output, $error] = runCli([$outOfRange, $outOfRange, ...$flags]);
        cliAssert($status === 2 && $output === '' && str_contains($error, 'intervalo finito'),
            'invalid finite range is reported before any mode can emit a report');
    }
    [$status, $output, $error] = runCli([$outOfRange, $outOfRange], '/main.php');
    cliAssert($status === 2 && $output === '' && str_contains($error, 'intervalo finito'),
        'legacy command uses the same numeric validation');

    file_put_contents($old, '{"score":1}');
    file_put_contents($new, '{"score":2}');
    foreach ([
        [['--stdin', $new], $old],
        [[$old, '--stdin'], $new],
    ] as [$operands, $source]) {
        [$status, $output, $error] = runCli(
            [...$operands, '--path=/score', '--fail-on-diff'], "/cli/inspect.php", $source
        );
        cliAssert($status === 1 && $error === '' && json_decode($output, true) === [
            ['op' => 'replace', 'path' => '/score', 'old' => 1, 'value' => 2],
        ], 'stdin works in either position and preserves filters and exit codes');
    }
    [$status, $output, $error] = runCli(['--stdin', '--stdin'], "/cli/inspect.php", $old);
    cliAssert($status === 2 && $output === '' && str_contains($error, 'apenas uma'),
        'stdin cannot be used twice');
    foreach ([
        ['{', 'JSON inválido'],
        ['{"score":1}' . str_repeat(' ', 2_000_000), '2 MB'],
    ] as [$input, $expectedError]) {
        file_put_contents($old, $input);
        [$status, $output, $error] = runCli(['--stdin', $new, '--format=csv'], "/cli/inspect.php", $old);
        cliAssert($status === 2 && $output === '' && str_contains($error, $expectedError),
            'stdin errors do not emit a partial report');
    }
    $checkBefore = '{"score":1,"category":"exemplo"}';
    $checkAfter = '{"score":2,"category":"exemplo"}';
    file_put_contents($old, $checkBefore);
    file_put_contents($new, $checkAfter);
    foreach ([
        [[$old, $old, '--check'], 0],
        [[$old, $new, '--check'], 1],
        [[$old, $new, '--check', '--op=remove'], 0],
        [[$old, $new, '--check', '--ignore-path=/score'], 0],
        [[$old, $new, '--check', '--compare-at=/score', '--fail-on-diff'], 1],
    ] as [$arguments, $expected]) {
        [$status, $output, $error] = runCli($arguments);
        cliAssert($status === $expected && $output === '' && $error === '',
            'check honours comparison and filters without printing data');
    }
    cliAssert(file_get_contents($old) === $checkBefore && file_get_contents($new) === $checkAfter,
        'check leaves both operands unchanged');
    foreach (['--summary', '--summary-counts', '--paths-only', '--format=json', '--format=csv'] as $other) {
        [$status, $output, $error] = runCli([$old, $new, '--check', $other]);
        cliAssert($status === 2 && $output === '' && str_contains($error, 'incompatível'),
            'check rejects explicit report modes: ' . $other);
    }
    file_put_contents($old, '{');
    [$status, $output, $error] = runCli(['--stdin', $new, '--check'], '/cli/inspect.php', $old);
    cliAssert($status === 2 && $output === '' && str_contains($error, 'JSON inválido'),
        'check still diagnoses invalid input on stderr');
    // Invalid option syntax must be diagnosed even when the operands cannot be read.
    $missing = $directory . '/ausente.json';
    foreach ([
        [[$missing, $new, '--array-mode=outro'], 'Modo de comparação inválido.', null],
        [[$missing, $new, '--path=cliente'], 'JSON Pointer deve começar com /', null],
        [['--stdin', $missing, '--compare-at=/cliente/~2'], 'Escape JSON Pointer inválido.', $old],
        [[$missing, $new, '--ignore-path=/ok', '--ignore-path=errado'], 'JSON Pointer deve começar com /', null],
        [[$missing, $new, ...array_fill(0, 101, '--ignore-path=/campo')], 'Informe até 100 caminhos ignorados.', null],
    ] as [$arguments, $expectedError, $input]) {
        [$status, $output, $error] = runCli($arguments, '/cli/inspect.php', $input);
        cliAssert($status === 2 && $output === '' && str_contains($error, $expectedError),
            'invalid options are diagnosed before operand access: ' . $expectedError);
    }
    // CI sharing can expose stderr too: never echo arbitrary invalid options.
    [$status, $output, $error] = runCli([$old, $new, '--summary-counts',
        '--private-marker=synthetic-private-value']);
    cliAssert($status === 2 && $output === '' && str_contains($error, 'Opção desconhecida')
        && !str_contains($error, 'private-marker') && !str_contains($error, 'synthetic-private-value'),
        'invalid arguments never leak arbitrary option text through diagnostics');
    file_put_contents($old, '{"fictional-private-key":1}');
    file_put_contents($new, '{"fictional-private-key":2}');
    [$status, $output, $error] = runCli([$old, $new, '--summary-counts']);
    cliAssert($status === 0 && $error === '' && json_decode($output, true) ===
        ['total' => 1, 'add' => 0, 'remove' => 0, 'replace' => 1]
        && !str_contains($output, 'fictional-private-key'), 'anonymous counts omit keys and values');
    echo "JsonInspector CLI: {$cliChecks} assertions passed.\n";
} finally {
    foreach (glob($directory . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($directory);
}
