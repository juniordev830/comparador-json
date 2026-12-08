# Comparar valores diretamente em um JSON Pointer

O filtro `--path` atua sobre diferenças já produzidas. Se a mudança foi
registrada no objeto ancestral ou no array inteiro, filtrar por um filho
não compara diretamente o valor desse filho.

## Critérios de aceitação

- `--compare-at=/caminho` compara os valores naquele JSON Pointer sem
  comparar valores irmãos. Os caminhos do relatório continuam absolutos.
- Um valor `null` existente é diferente de ausência: apenas à direita
  gera `add`, apenas à esquerda gera `remove`.
- Um caminho ausente nos dois documentos ou um Pointer inválido devolve
  código 2. Um índice de array fora da sintaxe não é tratado como ausência.
  Um Pointer vazio compara a raiz.
- O modo de arrays e os formatos continuam válidos para o valor selecionado.
  `--compare-at` não pode ser combinado com `--path`; o filtro antigo
  não muda. A opção não é um redator de segredos.
