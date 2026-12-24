# Arquitetura — Comparador JSON

## Escopo implementado

Ferramenta local PHP 8.3 CLI, sem dependências Composer, serviços remotos ou
persistência. A evolução da comparação por campo mantém o comando original
e acrescenta inspeção com filtros e formatos.

- [x] Validar dois documentos JSON, recusando sintaxe inválida, arquivos acima
  do limite, números fora da faixa finita e membros duplicados.
- [x] Destacar campos adicionados, removidos ou substituídos, com JSON Pointer.
- [x] Exportar relatório JSON, CSV ou texto; relatório filtrado, contagens
  isoladas ou exclusivamente código de saída pela CLI de inspeção.

## Responsabilidades reais

| Camada | Implementação |
| --- | --- |
| Interface original | [main.php](main.php), saída histórica e self-test |
| Interface de inspeção | [cli/inspect.php](cli/inspect.php), parâmetros e relatórios |
| Entrada | [JsonInspector](src/JsonInspector.php), leitura limitada de arquivos locais, stdin via CLI de inspeção |
| Validação e domínio | Decodificação nativa PHP, rejeição de chaves duplicadas, validação numérica, comparação por campo e JSON Pointer |
| Apresentação | Formatação JSON, texto com escapes de controle, CSV com neutralização de fórmulas, contagens |

O [diagrama do README](README.md#implementação) apresenta o fluxo. A validação
compartilhada determina se cada documento é aceito antes da comparação, não
altera os arquivos e não executa seus conteúdos. Os nomes são comparados após
decodificar escapes, sem normalização Unicode ou conversão de nomes numéricos.

## Limites

A entrada é limitada a 2 MB por documento; a CLI de inspeção limita a
profundidade a 64 níveis e a 10.000 diferenças antes dos filtros. A CLI legada
mantém profundidade de 128. Relatórios não aplicam alterações e não constituem
JSON Patch RFC 6902. Inteiros maiores que a faixa nativa permanecem strings;
valores e caminhos podem ser sensíveis, conforme o formato selecionado.

Symfony Console e validação JSON Schema são propostas futuras, não
dependências da versão atual. Não há API web, autenticação ou distribuição
comercial definida.

## Validação

Use os procedimentos do [guia](docs/GUIA_DE_VALIDACAO.md), com dados fictícios
e os testes locais e de CI associados à revisão exata. Licença ainda não
definida.
