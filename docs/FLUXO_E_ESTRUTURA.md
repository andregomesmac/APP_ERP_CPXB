# CPXB ERP — Fluxo e Estrutura (Documento de Manutenção)

> Objetivo: documentar a estrutura do repositório e os principais fluxos de negócio para facilitar manutenção por outros engenheiros.

---

## 1) Visão Geral do Sistema

O **CPXB ERP** é uma aplicação **PHP** (procedural) com telas por arquivo (sem framework explícito) e **renderização via includes**. O sistema é composto por módulos:

- **Landing / onboarding**
- **Autenticação e sessão**
- **Área administrativa (admin)**: Vendas/PDV, Caixa, Pedidos, Estoque, Importação XML, Fiscal/Emissão, Financeiro, Configurações.
- **Cadastros (cadastro)**: Clientes, Fornecedores, Produtos, Serviços, Funcionários, Veículos, Empresa.
- **Integrações**:
  - **Hub Financeiro (CPXB)** via HTTP (cURL)
  - **Webhook de assinatura** (api)
  - **Fiscal (SEFAZ/Transmissão)** via classes em `classes/`
- **Ponto Digital** (pasta `ponto/`)

---

## 2) Estrutura do Repositório (árvore)

### 2.1 Pastas de alto nível

- **`admin/`**: endpoints e telas do painel principal
- **`cadastro/`**: telas de cadastro e processo de criação de empresa
- **`api/`**: endpoints de integração externa (ex.: webhook)
- **`assets/`**: recursos estáticos (CSS/JS/imagens)
- **`classes/`**: camada de integração/transmissão fiscal
- **`config/`**: core de configuração, DB, sessão e funções compartilhadas
- **`includes/`**: componentes reutilizáveis (ex.: sidebar/menu)
- **`login/`**: autenticação
- **`ponto/`**: módulo de ponto digital
- **`storage/`**: certificados, logos, uploads e imagens do ponto, xml importados

### 2.2 Arquivos e responsabilidades principais (já levantadas)

#### Núcleo / configurações
- `config/config.php`
  - Define `BASE_URL` (rota base do sistema)
  - Define credenciais de banco (`DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`)
  - Define integração com Hub Financeiro: `HUB_API_URL`, `HUB_AUTH_TOKEN`
  - Inicia timezone e garante `session_start()` (se sessão não iniciada)

- `config/database.php`
  - Implementa `class Database` como singleton de **conexão PDO**
  - Configura `PDO::ATTR_ERRMODE` para lançar exceções
  - Configura timeout (`PDO::ATTR_TIMEOUT`)

- `config/functions.php`
  - `solicitarCobrancaHub($dados_empresa, $valor, $descricao)`
    - monta payload e chama Hub via cURL
    - retorna `{ code, body }`
  - Helpers:
    - `formatarMoeda()`
    - `limparDocumento()`

- `config/session.php`
  - Garante sessão iniciada
  - Valida existência de `$_SESSION['user_id']`
  - Valida “token de sessão única” comparando `session_token` no banco
  - Valida `empresas.status_assinatura` e aplica bloqueio/redirect para `admin/minha_assinatura.php` (quando aplicável)
  - Expõe variáveis globais de contexto:
    - `$sessao_user_id`, `$sessao_user_nome`, `$sessao_user_nivel`
    - `$sessao_empresa_id`, `$sessao_empresa_nome`
    - `$sessao_plano_id`

#### Autorização/UX por plano
- `includes/sidebar.php`
  - Renderiza menu do sistema (com submenus)
  - Calcula permissões com base em `$sessao_plano_id`, `$sessao_user_nivel` e estado de trial
  - Implementa “bloqueio por plano”:
    - ao tentar acessar recurso premium, abre modal upsell (`openPremiumModal`)
  - Mostra Status Bar fixa e (quando trial) banner com contador e botão de assinatura

#### Assinatura
- `api/webhook_assinatura_cpxb.php`
  - Valida token do webhook (`Authorization`)
  - Interpreta payload:
    - extrai `empresa_id` a partir de `externalReference`
    - processa eventos `PAYMENT_RECEIVED`, `PAYMENT_CONFIRMED`, `PAYMENT_OVERDUE`, `SUBSCRIPTION_CANCELED`
  - Atualiza `empresas.status_assinatura` (ex.: `ativo`, `inadimplente`, `cancelada`)

#### Landing
- `index.php`
  - Landing para captação de lead e onboarding
  - Linka para `/login/` e para `/cadastro/nova_empresa.php?plano=...`

#### Segurança / roteamento
- `.htaccess`
  - `Options -Indexes`
  - Bloqueia acesso a `config/`, `storage/` e restringe acesso a arquivos em `/api/` com regra específica
  - `RewriteCond` para roteamento padrão quando arquivo/pasta não existe

---

## 3) Fluxo de Requisição (padrão)

### 3.1 Exemplo (páginas que dependem de sessão)
1. O browser solicita um endpoint PHP (ex.: `admin/financeiro.php`).
2. O PHP carrega `config/config.php` (ou via `require_once` no endpoint).
3. A sessão é verificada em `config/session.php`:
   - garante sessão iniciada
   - valida `user_id`
   - valida token único no banco
   - valida status do tenant (`status_assinatura`)
4. `includes/sidebar.php` é incluída nas telas, calculando:
   - permissões por plano (trial/premium)
   - renderização e bloqueios por plano
   - status do operador (status bar)
5. A tela executa queries (via `Database`) e renderiza UI/HTML.

### 3.2 Integração de assinatura (webhook → tenant)
1. Um provedor externo chama `api/webhook_assinatura_cpxb.php`.
2. O webhook valida `HUB_AUTH_TOKEN`.
3. O webhook atualiza `empresas.status_assinatura` conforme o evento.
4. Na próxima request autenticada:
   - `config/session.php` lê `status_assinatura`
   - aplica redirect para `admin/minha_assinatura.php` se bloqueado.

---

## 4) Fluxos de Negócio (mapa inicial — pendente de detalhamento por leitura das telas)

> Nesta versão do documento, o **núcleo** e **assinatura/permissões** estão detalhados. Os demais fluxos precisam ser fechados com leitura dos endpoints em `admin/`, `cadastro/`, `ponto/` e `classes/`.

### 4.1 Tentativas de bloqueio por status do tenant
- Fonte da verdade: `empresas.status_assinatura`.
- Aplicação em dois pontos:
  1. `config/session.php` redireciona quando bloqueado.
  2. `includes/sidebar.php` bloqueia recursos premium e exibe modal/upsell.

### 4.2 Trial (teste grátis)
- Fonte da verdade (pela UI): `empresas.data_fim_teste` e `empresas.status_assinatura`.
- `sidebar.php`:
  - calcula `$is_trial`
  - calcula `$trial_ends_at`
  - se trial expirou, executa redirect para logout.
- `sidebar.php` também monta contador em JS e banner com CTA.

### 4.3 Hub Financeiro (cobranças)
- Fonte: `config/functions.php::solicitarCobrancaHub`.
- Fluxo típico esperado (a confirmar ao ler `admin/financeiro.php`):
  1. usuário aciona ação de cobrança no módulo financeiro
  2. o ERP monta payload e chama Hub via cURL
  3. ERP persiste dados do link/retorno e exibe UI

---

## 5) Pontos de Integração (external services)

### 5.1 Hub Financeiro
- Endpoint base: `HUB_API_URL = https://financeiro.cpxb.com.br/api/gateway.php`
- Autenticação: header `Authorization: HUB_AUTH_TOKEN`
- Implementação: `solicitarCobrancaHub()`

### 5.2 Fiscal (SEFAZ)
- Implementação inicial detectada: `classes/SefazTransmitter.php`
- Execução ocorre em telas `admin/emissao_*.php`
- (Detalhar após leitura completa das telas e classes.)

---

## 6) Checklist para Manutenção (o que “sempre” checar)

1. **Qual o arquivo que define permissões e trial?**
   - `config/session.php` e `includes/sidebar.php`

2. **Qual a origem do status do tenant?**
   - `empresas.status_assinatura` (atualizado por webhook)

3. **Qual o padrão para criar telas novas?**
   - incluir `config/config.php`, `config/session.php` (se for área logada)
   - incluir `includes/sidebar.php`
   - consultar DB via `Database`

4. **Onde estão integrações externas?**
   - `config/functions.php` (Hub financeiro)
   - `api/*` (webhooks)
   - `classes/*` (SEFAZ/transmissão)

---

## 7) Próximas Melhorias do Documento (para versão completa)

- Ler e documentar os endpoints e fluxos em:
  - `admin/` (PDV/pedidos/caixa/financeiro/fiscal/estoque/importar XML/config fiscal)
  - `cadastro/` (produtos e vínculos que afetam estoque e emissão)
  - `ponto/index.php`
  - `classes/` (transmissão SEFAZ)
  - `login/*`
- Inserir no documento:
  - diagramas de sequência (texto) por módulo
  - lista de tabelas acessadas (quando aparecer nos SQLs)
  - pontos de log (`error_log` existentes)

---

> Documento criado para ser incrementado. A versão final será “fechada” após leitura dos arquivos citados na seção 7.

