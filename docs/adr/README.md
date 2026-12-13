# Registros de decisão de arquitetura (ADR)

Cada ADR registra uma decisão que o código deve seguir e o motivo dela. As regras marcadas como **imutáveis** só mudam com um novo ADR que substitua o anterior. O ADR antigo fica no repositório com o status `substituído por NNNN`.

- Nome: `NNNN-titulo-em-kebab-case.md`, numeração sequencial.
- Status: `proposto` → `aceito` (ou `rejeitado`) → eventualmente `substituído por NNNN`.
- Fluxo: o ADR vem antes do código. Os testes reproduzem as regras do ADR e a implementação vem depois.

| Nº | Título | Status |
|---|---|---|
| [0001](0001-autenticacao-jwt.md) | Autenticação da API com JWT | aceito |
| [0002](0002-armazenamento-de-arquivos-em-discos.md) | Armazenamento de arquivos em discos (local, S3 e Google Drive) | aceito |
| [0003](0003-requisicoes-http-de-saida.md) | Requisições HTTP de saída por uma ferramenta só | aceito |
| [0004](0004-crud-com-grid-e-formschema.md) | CRUD básico com Grid e FormSchema | aceito |
