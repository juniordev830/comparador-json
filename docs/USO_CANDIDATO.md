# Comparador JSON — candidato CLI local 0.1.0

Este ZIP contém somente os módulos PHP, guia e manifesto SHA-256.
Não inclui PHP, dependências, exemplos de dados, cache, relatórios ou
credenciais. Requer PHP CLI 8.3 ou superior; não usa rede ou Composer.
O código autoral não tem licença declarada: o candidato é para validação
local, não autorização de distribuição comercial.

Extraia em um diretório novo e privado. No Linux verifique o manifesto
com `sha256sum -c SHA256SUMS` na pasta extraída. Isso verifica integridade,
não autenticidade. Forneça dois arquivos JSON próprios e autorizados.

```sh
php main.php --self-test
php cli/inspect.php --help
php cli/inspect.php antes.json depois.json --summary-counts --fail-on-diff
php cli/inspect.php antes.json depois.json --check
```

O resumo contém apenas total, add, remove e replace após filtros.
O modo check só comunica diferença pelo código de saída. O modo
paths-only NÃO é anônimo: caminhos podem conter dados pessoais.
Argumentos de linha de comando podem aparecer no histórico ou na lista de
processos; não passe segredos. Use diretórios privados e fontes estáveis.
O programa não altera os documentos. CLI de inspeção: código 0 sucesso
(ou igualdade no check), 1 diferença quando solicitado, 2 erro. Arquivos
até 2.000.000 bytes; máximo 10.000 diferenças na CLI de inspeção.
Não é JSON Patch, JSON Schema nem um serviço de armazenamento.

Ao atualizar, extraia o novo pacote em outro diretório, verifique hashes e
autoteste. Se falhar, execute a versão anterior; mantenha os arquivos
comparados fora de ambas as pastas. Não há migração nem publicação automática.
