# Impedir opções ambíguas no comparador

- Na CLI avançada, --array-mode, --format, --path e --compare-at são
  parâmetros de valor único. Uma segunda ocorrência (mesmo com o mesmo
  valor) encerra com código 2. Não grava nem imprime um relatório parcial.
- --ignore-path permanece repetível e --summary-counts e códigos de
  saída mantêm o contrato nos comandos não ambíguos.
- O comparador original e os documentos de entrada não são alterados.
