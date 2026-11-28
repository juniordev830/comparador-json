# Engenharia reversa e estudo — Comparador JSON

## Objetivo e fluxo

Comparação local de JSON, filtros por caminho e relatórios. JsonInspector preserva objetos e arrays como tipos distintos. compare emite diferenças e a CLI aplica filtros por JSON Pointer antes de escolher a apresentação.

**Tecnologias identificadas** · PHP.

**Revisão de referência** · `eeaafa294a8b`.

O limite por documento é 2 MB, a profundidade máxima é 64 e a comparação para na tentativa de emitir mais de 10.000 diferenças. O modo por índice compara posição. Para objetos, as chaves são ordenadas antes de percorrer seus filhos.

A raiz usa o ponteiro vazio. Uma chave contendo barra usa `~1` e uma chave contendo til usa `~0`. O filtro de exclusão opera sobre as diferenças já coletadas. Para comparar um caso real a partir de dados fictícios, use [antes.json](../examples/antes.json) e [depois.json](../examples/depois.json).

## Mapa do código

| Caminho | Papel de leitura | Símbolos selecionados |
| --- | --- | --- |
| [cli/inspect.php](../cli/inspect.php) | Implementação | `usage`, `run` |
| [main.php](../main.php) | Ponto de leitura para entrada ou composição | `pointer`, `diff`, `readJson`, `expect` |
| [src/JsonInspector.php](../src/JsonInspector.php) | Implementação | `GX`, `JsonInspector`, `read`, `decode`, `pointer`, `unescapePointer`, `segments`, `at`, `compare` |

## Configuração e referências

Referências existentes: [ARQUITETURA.md](../ARQUITETURA.md), [docs/GUIA_DE_VALIDACAO.md](GUIA_DE_VALIDACAO.md).

## Roteiro de estudo e desenvolvimento

1. Comece pelo fluxo descrito acima e localize seus pontos de entrada no mapa. Acompanhe uma entrada válida até a transformação ou a resposta.
2. Abra um teste relacionado ao fluxo e descreva qual regra ele protege. Compare o tratamento esperado para entradas válidas, inválidas e nos limites.
3. Ao adicionar uma regra, determine qual módulo controla o dado e cubra o caso nesse nível. Em seguida, confira o efeito no comando, na API ou na interface de entrada.

**Pergunta de entrevista**

Por que uma inserção no começo de um array pode dar várias mudanças no modo por índice?

## Testes versionados

Arquivos para começar a leitura dos cenários de teste: [tests/CliTest.php](../tests/CliTest.php), [tests/JsonInspectorTest.php](../tests/JsonInspectorTest.php).

Os comandos e versões de runtime usados no CI ficam em [.github/workflows/ci.yml](../.github/workflows/ci.yml).

[Voltar ao README](../README.md).
