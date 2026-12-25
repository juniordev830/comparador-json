# Comparador JSON

**Navegação** · [Primeiro uso](#primeiro-uso-conferir-uma-alteração-de-configuração) · [Comparar documentos](#comparar-documentos) · [Ignorar caminhos específicos](#ignorar-caminhos-específicos) · [Implementação](#implementação) · [Código e estudo](docs/ENGENHARIA_REVERSA.md)

Comparador local de documentos JSON em **PHP 8.3**, com inspeção de mudanças por campo, suporte a JSON Pointer e relatórios em JSON, texto e CSV. Não utiliza bibliotecas externas nem serviços de nuvem.

## Primeiro uso: conferir uma alteração de configuração

Na raiz do clone, com PHP 8.3 CLI, use os dois arquivos fictícios que já
acompanham o projeto. Nenhum comando abaixo altera arquivos ou precisa de
rede. Veja primeiro o que mudou em `perfil`, sem imprimir seus valores:

```bash
php cli/inspect.php examples/antes.json examples/depois.json --path=/perfil --paths-only --format=text
```

Saída esperada:

```text
REPLACE /perfil/ativo
```

Para decidir se houve remoção ou substituição em `perfil`, use o código de
saída em um script Bash. O bloco distingue um campo alterado de uma falha
de execução, sem imprimir valores nem mascarar erros de entrada:

```bash
if php cli/inspect.php examples/antes.json examples/depois.json --path=/perfil --op=remove,replace --check; then
  echo 'Nenhuma remoção ou substituição em perfil'
else
  status=$?
  case "$status" in
    1) echo 'Revisão necessária: perfil mudou' ;;
    *) printf 'Falha na comparação (código %s)\n' "$status" >&2; exit "$status" ;;
  esac
fi
```

Com esses arquivos, o bloco escreve `Revisão necessária: perfil mudou`.
Se trocar o segundo arquivo por `examples/antes.json`, ele escreve
`Nenhuma remoção ou substituição em perfil`. Um caminho de arquivo
inexistente produz um diagnóstico e código 2, não uma diferença.

## Comparar documentos

O comando original continua funcionando:

```bash
php main.php examples/antes.json examples/depois.json
```

No comando original, uma diferença dentro de um array gera uma única
substituição no caminho do array. A ordem dos elementos importa, mas a
ordem das chaves dos objetos não; `1` e `1.0` continuam distinguíveis no
relatório.

A nova CLI oferece relatórios e filtros:

```bash
php cli/inspect.php examples/antes.json examples/depois.json
php cli/inspect.php examples/antes.json examples/depois.json --format=text
php cli/inspect.php examples/antes.json examples/depois.json --format=csv > relatorio.csv
php cli/inspect.php examples/antes.json examples/depois.json --array-mode=index
php cli/inspect.php examples/antes.json examples/depois.json --path=/cliente --summary
php cli/inspect.php examples/antes.json examples/depois.json --compare-at=/cliente
php cli/inspect.php examples/antes.json examples/depois.json --summary-counts --fail-on-diff
php cli/inspect.php examples/antes.json examples/depois.json --op=remove --fail-on-diff
php cli/inspect.php examples/antes.json examples/depois.json --ignore-path=/metadata/updatedAt
```

Para comparar o JSON gerado por outro comando sem salvá-lo em um arquivo,
use `--stdin` no lugar de um dos dois arquivos:

```bash
cat examples/depois.json | php cli/inspect.php examples/antes.json --stdin --summary
```

A entrada padrão aceita o mesmo limite de 2 MB e as mesmas validações de
um arquivo. Documentos com nomes de membros repetidos no mesmo objeto são
recusados, inclusive quando um nome usa escapes equivalentes (por exemplo,
`"id"` e `"\u0069d"`). Ambas as CLIs retornam código 2 e diagnóstico genérico,
sem relatório parcial nem exposição do nome ou dos valores. Nomes iguais em
objetos diferentes continuam válidos. Use `--stdin` em apenas uma posição. O comando original
`php main.php` continua aceitando somente arquivos.

`--summary` inclui os caminhos alterados. Para compartilhar só contagens, use `--summary-counts`: a saída JSON contém apenas `total`, `add`, `remove` e `replace`, após os filtros, sem caminhos nem valores. Não combine com `--summary` nem com formatos não JSON.

Use `--paths-only` para revisar quais campos mudaram sem exibir os valores
anteriores ou novos: o JSON contém apenas `op` e `path` para cada mudança
selecionada. Combine com `--format=text` para ver uma operação e um caminho
por linha no terminal, também sem valores. Combine com `--format=csv` para
obter uma planilha com somente as colunas `operacao` e `caminho`. O modo respeita
os filtros e `--fail-on-diff`. Não combine com resumos. Se os próprios nomes dos campos forem sensíveis,
prefira `--summary-counts`.

Com `--fail-on-diff`, o programa retorna código **1** quando identifica diferenças, podendo ser usado em pipelines. Sem diferenças, retorna **0**; erro de parâmetro ou leitura retorna **2**.

Para um pipeline que só usa o código de saída, prefira `--check`: retorna
**0** sem diferenças selecionadas, **1** com diferenças após os filtros e
**2** em caso de erro. Não imprime relatório (diagnósticos de erro ainda
saem em stderr). Respeita os mesmos limites de entrada e comparação e não
pode ser combinado com `--format`, `--paths-only` ou resumos.

```bash
php cli/inspect.php examples/antes.json examples/depois.json --check --op=remove
```



As opções `--array-mode`, `--format`, `--path`, `--compare-at` e `--op` só podem aparecer uma vez por chamada. Repetir uma delas encerra com código 2 em vez de substituir o valor anterior. Use `--ignore-path` para informar vários caminhos a ignorar. A sintaxe das opções, incluindo JSON Pointers, é verificada antes da leitura dos arquivos ou da entrada padrão.

Use `--op=add`, `--op=remove` ou `--op=replace` para mostrar apenas um
tipo de mudança. Para revisar campos que entraram ou saíram sem ver
substituições de valores, passe uma lista em uma única opção, como
`--op=add,remove --paths-only`. Não inclua espaços, itens vazios ou
operações repetidas. A ordem da lista não muda a ordem do relatório.
O filtro vale para JSON, texto, CSV, resumos e
`--fail-on-diff` e pode ser combinado com filtros de caminho. Por exemplo,
em um pipeline, `--op=remove --fail-on-diff` retorna 1 apenas se houver
remoções nos caminhos selecionados. Se arrays forem tratados como atômicos,
mudanças dentro deles podem continuar aparecendo como `replace`.

## Ignorar caminhos específicos

Use `--ignore-path=/caminho` uma ou mais vezes para retirar determinadas alterações de relatórios, resumo e do código de saída `--fail-on-diff`. A opção usa JSON Pointer, inclusive `~1` para barras e `~0` para tils. O filtro respeita segmentos: ignorar `/audit` não ignora `/auditor`.

**Limitação importante:** o filtro é aplicado **após** a comparação e não oculta informações na memória nem remove mudanças em um caminho ancestral; não use como redator de segredos. No modo `atomic` para arrays, mudanças nos filhos aparecem no caminho do array inteiro. O limite de 10.000 alterações continua aplicado antes do filtro.

Quando precisar comparar o valor de um campo diretamente, use
`--compare-at=/a/b`. Funciona também em um filho de array no modo padrão,
mantém caminhos absolutos no relatório e distingue campo ausente de `null`.
Ausência nos dois arquivos é erro. Não combine com `--path` nem use como
redator de dados. Veja os [critérios](docs/specs/comparar-diretamente-no-pointer.md).

## Implementação

<!-- mapa-arquitetura: referencia-2026-12-17 -->
```mermaid
flowchart TD
    subgraph MAPA["Fluxo do projeto"]
        subgraph ENTRADA["Entradas locais"]
            files("Dois documentos de exemplo<br/>examples/antes.json · depois.json")
            stdin("Um documento via entrada padrão<br/>cli/inspect.php · --stdin")
        end
        subgraph TERMINAL["Comandos PHP"]
            original("Comparação original<br/>main.php")
            inspect("Opções, filtros e diagnóstico<br/>cli/inspect.php")
        end
        subgraph NUCLEO["Biblioteca de inspeção"]
            parse("Leitura limitada, sintaxe e chaves únicas<br/>src/JsonInspector.php · read / decode")
            diff("Comparação e JSON Pointer<br/>src/JsonInspector.php · compare / compareAt")
            format("Contagens e formatação<br/>src/JsonInspector.php · summary / asText / asCsv")
        end
        subgraph SAIDA["Resultados no terminal"]
            report("Relatório JSON, texto ou CSV<br/>cli/inspect.php · stdout")
            check("Só o código de saída<br/>cli/inspect.php · --check")
        end

        files -->|"informa os dois arquivos"| original
        files -->|"informa os operandos"| inspect
        stdin -.->|"substitui um arquivo"| inspect
        original -->|"lê e valida arquivos"| parse
        inspect -->|"lê e valida a entrada"| parse
        parse -->|"fornece os documentos"| diff
        diff -->|"entrega as mudanças selecionadas"| format
        format -->|"emite o formato escolhido"| report
        diff -.->|"sinaliza se houve diferença"| check
    end
    classDef entrada fill:#dcecfb,stroke:#587b9a,color:#172c42
    classDef comandos fill:#ddf2e6,stroke:#498467,color:#193b2c
    classDef nucleo fill:#fbe8d7,stroke:#a07146,color:#462d1a
    classDef saida fill:#f7dfe8,stroke:#9b6280,color:#43243a
    class files,stdin entrada
    class original,inspect comandos
    class parse,diff,format nucleo
    class report,check saida
    style ENTRADA fill:#f0f7fd,stroke:#587b9a,color:#172c42,rx:12,ry:12
    style TERMINAL fill:#eff8f2,stroke:#498467,color:#193b2c,rx:12,ry:12
    style NUCLEO fill:#fff4e8,stroke:#a07146,color:#462d1a,rx:12,ry:12
    style SAIDA fill:#fdf1f5,stroke:#9b6280,color:#43243a,rx:12,ry:12
    style MAPA fill:#e4e8fb,stroke:#9b8cba,color:#232642,rx:14,ry:14
```

A [CLI original](main.php) preserva a saída JSON histórica para documentos sem ambiguidades. A [CLI de inspeção](cli/inspect.php)
reutiliza a [biblioteca PHP](src/JsonInspector.php) para comparar os dados e permite escolher
o relatório ou somente o código de saída. As [entradas de exemplo](examples/antes.json) são fictícias.

- Comparação profunda de objetos com caminhos ordenados e escape correto de JSON Pointer.
- Preservação das diferenças entre objeto vazio, array vazio, `null`, números e strings.
- Dois modos de comparação de arrays: `atomic` (trata arrays inteiros como valores) e `index` (compara por posição).
- Consulta de valores em qualquer JSON Pointer existente, inclusive escapes de `/` e `~`.
- Filtro por subárvore e resumo por operações adicionadas, removidas ou substituídas.
- Relatório em texto para revisão humana e CSV com proteção contra fórmulas de planilha.
- Limites de segurança: 2 MB por arquivo, profundidade de 64 níveis e até 10.000 diferenças na CLI de inspeção; a CLI original preserva sua profundidade histórica de 128 e formato de saída.
- Os documentos são apenas lidos; nenhuma alteração é aplicada a eles.
- As duas CLIs rejeitam números que o PHP converteria em infinito, antes de gerar qualquer relatório. Inteiros acima da faixa nativa continuam lidos como texto para preservar os dígitos.

**Importante:** o relatório é um diagnóstico e **não** deve ser tratado como um JSON Patch RFC 6902 pronto para aplicar. O modo `index` não implementa identificação inteligente de elementos de lista e pode considerar uma inserção no começo da lista como várias substituições.

## Candidato CLI local 0.1.0

A receita abaixo gera um ZIP reproduzível com uma lista fixa dos três arquivos
PHP, o [guia](docs/USO_CANDIDATO.md) e manifesto SHA-256. Não inclui dados,
relatórios, credenciais, dependências ou PHP. O destino deve ser novo.

```sh
mkdir -p build
python3 scripts/package_cli.py build/comparador-json-0.1.0.zip
python3 tests/test_package.py
python3 scripts/benchmark_cli.py
```

O teste reconstrói dois ZIPs idênticos e executa ambas as interfaces a partir
da pasta extraída. O código permanece sem licença autoral declarada
([orientação oficial do GitHub](https://docs.github.com/pt/repositories/managing-your-repositorys-settings-and-features/customizing-your-repository/licensing-a-repository));
a receita não autoriza distribuição comercial.

Medição local de referência em 24/12/2026, Linux x86-64/PHP 8.4.27,
comparação de dois objetos fictícios com todos os valores alterados.
Inclui inicialização do processo, leitura, comparação e contagens JSON:
dois aquecimentos e dez amostras seriais, em milissegundos.

| Campos diferentes | Mediana (ms) | Máximo (ms) |
| ---: | ---: | ---: |
| 100 | 14,07 | 19,12 |
| 1.000 | 12,16 | 18,88 |
| 10.000 | 38,30 | 55,83 |

Não é SLA, medição de memória ou garantia para documentos diferentes.
Use somente documentos autorizados; o resumo omite nomes e valores, e
opções inválidas não repetem argumentos na mensagem de erro. O histórico
do shell/processos e relatórios detalhados podem conter dados sensíveis.

## Testes

```bash
php -l main.php
php -l src/JsonInspector.php
php -l cli/inspect.php
php main.php --self-test
php tests/JsonInspectorTest.php
php tests/CliTest.php
```

Os mesmos testes são executados no GitHub Actions com PHP 8.3. Dados de exemplo são fictícios; não envie documentos com segredos para o repositório.

## Biblioteca

```php
<?php
require 'src/JsonInspector.php';

use GX\JsonTools\JsonInspector;

$antes = JsonInspector::decode('{"a":1,"b":[1,2]}');
$depois = JsonInspector::decode('{"a":2,"b":[1,3]}');
$changes = JsonInspector::compare($antes, $depois, 'index');
echo JsonInspector::asText($changes);
```

## Licença

Ainda não definida.

## Roteiro de qualidade

Consulte o [guia de validação e manutenção](docs/GUIA_DE_VALIDACAO.md) para reproduzir testes, entender as limitações e revisar mudanças com segurança.

## Saída de relatórios e entradas não confiáveis

Caminhos JSON Pointer podem conter caracteres de controle fornecidos pelos documentos. O relatório de texto os representa como sequências `\\xNN` para evitar simulação de linhas ou códigos ANSI no terminal. O CSV neutraliza fórmulas precedidas por espaços ou controles.

## Código e roteiro de estudo

Por que uma inserção no começo de um array pode dar várias mudanças no modo por índice? O [guia de engenharia reversa](docs/ENGENHARIA_REVERSA.md) reúne o mapa dos módulos e uma pergunta técnica baseada no projeto.

Mantido por [João Junior](https://github.com/juniordev830).
