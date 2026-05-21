# CPXB ERP — Fluxo e Estrutura (Fluxograma de Navegação Completo)

> Documento gerado para manutenção. O objetivo é mapear **cada caminho** (entrada/roteamento/condicionais/assinatura/permissões) e **como a navegação acontece** entre endpoints.
>
> **Formato:** fluxograma em texto (Mermaid-like semântica). Onde não há evidência direta no código, o nó é listado como *“(a confirmar ao ler o endpoint)”*.

---

## 0) Convenções

- **NÓ (arquivo)**: um endpoint PHP/HTML.
- **ARESTA**: “->” representa redirecionamento, clique de menu, ou destino padrão.
- **[COND]**: condição explícita no código.
- **[PONTEIRO]**: destino vindo de JS/HTTP externo (ex.: hub webhook).
- **[PREMISSA]**: regra inferida do padrão, mas não confirmada no código específico do endpoint.

---

## 1) Núcleo do Sistema (entrada comum)

### 1.1 Raiz/landing
- `index.php` (landing) -> `"/login/"` (Entrar no Sistema)
- `index.php` -> `"/cadastro/nova_empresa.php?plano=1|2|3"` (Ver planos / iniciar cadastro)

### 1.2 Autenticação
- `login/index.php` (tela login + checkout/trava de sessão)
- `login/auth.php` (processa POST e cria sessão única)
- `login/logout.php` (desloga e redireciona)

**Fluxo do Login (GET/POST)**
1. **Tela**: `login/index.php`
2. **[COND]** se `$_SESSION['user_id']` existe **E não** `trial_expirado`:
   - `login/index.php` -> `/admin/`
3. **[COND]** se houver `sessao_ativa` no GET:
   - `login/index.php` exibe formulário com `force_login=1`
4. **POST**: `login/index.php` -> `login/auth.php`
5. `login/auth.php`:
   - [COND] `REQUEST_METHOD !== POST` -> redirect `/login/index.php`
   - valida e-mail, senha, usuário/empresa no BD
   - [COND] `user_status != 'ativo'` -> `/login/index.php?erro=...`
   - [COND] `status_assinatura` não em `['ativo','ativa','trial']` -> erro
   - [COND] sessão concorrente detectada e `force_login != '1'`:
     - redirect `/login/index.php?sessao_ativa=1&email=...`
   - `session_regenerate_id(true)`
   - atualiza `usuarios.session_token` e `ultima_atividade`
   - preenche `$_SESSION[...]`
   - [COND] `status_empresa === 'trial'` e `data_fim_teste` expirou:
     - redirect `/login/index.php?trial_expirado=1`
   - success: -> `/admin/`

**Logout**
- `login/logout.php`:
  - limpa `$_SESSION`
  - destrói sessão/cookies
  - redireciona -> `/login/`

---

## 2) Bloqueios Globais de Requisição (Gating)

### 2.1 Core de sessão (verificações obrigatórias)
- `config/session.php`

**Fluxo ao carregar uma tela protegida**
- [COND] `session_status() === PHP_SESSION_NONE` -> `session_start()`
- [COND] `!isset($_SESSION['user_id'])` -> `/login/index.php?erro=...`
- valida sessão única:
  - consulta `usuarios.session_token` no banco
  - [COND] token difere -> `session_destroy()` -> `/login/index.php?erro=...`
- atualiza `usuarios.ultima_atividade`.
- valida “pulso do tenant”:
  - consulta `empresas.status_assinatura`
  - [COND] nenhum registro -> logout `/login/logout.php`
- [COND] status atual em `['bloqueado','inadimplente','cancelada','inativo']`:
  - se a página atual NÃO for `admin/minha_assinatura.php` e NÃO for `logout.php`:
    - redirect -> `BASE_URL/admin/minha_assinatura.php`
- expõe variáveis globais:
  - `$sessao_user_id`, `$sessao_user_nome`, `$sessao_user_nivel`
  - `$sessao_empresa_id`, `$sessao_empresa_nome`
  - `$sessao_plano_id`

### 2.2 Menu/Permissões e trial (UI + travas)
- `includes/sidebar.php`

**Derivações do Menu**
- `$is_admin = nivel_permissao in ['admin','gerente']`
- `$plano_atual_id = (int)$sessao_plano_id` (default 1)
- `$is_essencial_ou_superior = in_array(plano_atual_id,[2,3])`
- `$is_premium = (plano_atual_id===2)`

**Trial (UI + redirect hard)**
- busca em `empresas`:
  - `token_hex`, `status_assinatura`, `data_fim_teste`
- [COND] `status_assinatura` não está em `['ativa','ativo']` e existe `data_fim_teste`:
  - marca `$is_trial=true` e define `$trial_ends_at`
  - [COND] `strtotime($trial_ends_at) < time()`:
    - `sidebar.php` -> `login/logout.php?motivo=trial_expirado` (via `window.location`)

**Bloqueio por plano (modal upsell)**
- `renderMenuLink(... $requer_plano_pago, $possui_acesso ...)`
  - [COND] recurso premium requerido e `!$possui_acesso`:
    - link renderiza `locked-link` + `openPremiumModal(event)`
  - caso contrário: gera `<a href="BASE_URL/rota">`

---

## 3) Assinatura e Provisionamento (Hub Financeiro)

### 3.1 Webhook de assinatura
- `api/webhook_assinatura_cpxb.php`

**Fluxo de webhook**
1. valida header `Authorization` == `HUB_AUTH_TOKEN`
2. lê JSON payload do Hub
3. extrai `empresa_id` via `externalReference`
4. [COND] `event in ['PAYMENT_RECEIVED','PAYMENT_CONFIRMED']`:
   - `empresas.status_assinatura='ativo'`
5. [COND] `event in ['PAYMENT_OVERDUE','SUBSCRIPTION_CANCELED']`:
   - `PAYMENT_OVERDUE` -> `inadimplente`
   - `SUBSCRIPTION_CANCELED` -> `cancelada`
6. responde JSON

> Consequência prática: na próxima tela protegida, `config/session.php` percebe status e pode redirecionar para `admin/minha_assinatura.php`.

### 3.2 Tela de Planos (gestão/checkout UI)
- `admin/planos.php`

Fluxo:
- inclui `config/session.php`
- lê tabela `planos` e monta cards
- botão:
  - se for upgrade: -> `admin/assinatura.php?upgrade={id}`

### 3.3 Tela de Assinatura (checkout vs renovação)
- `admin/assinatura.php`

**Roteamento de estado**
- [COND] `GET upgrade` existe:
  - modo *checkout* (injeta `upgrade_plano_id`)
- senão:
  - modo *renovação/pendência* (usa plano atual em `empresas.plano_id`)

**Processamento de pagamento (POST)**
- [COND] `POST gerar_pagamento`:
  - chama `solicitarCobrancaHub($dados_cobranca, $valor_plano, $desc)`
  - [COND] retorno 2xx e `url_pagamento` existe:
    - redirect -> URL do Hub/Gateway
  - senão:
    - renderiza dump/erro

---

## 4) Fluxograma por Módulo (rotas principais)

> Abaixo estão os endpoints encontrados no repositório. Onde o código não foi lido neste ciclo, o nó fica como “(pendente de detalhar)”.

### 4.1 Admin (painel e módulos de negócio)

#### Dashboard
- `admin/index.php` -> (pendente: ler arquivo para conexões internas)
- `admin/` (dir prefix) é usado como “Dashboard” no menu.

#### Vendas / PDV
- `admin/pdv.php` (via menu “PDV Varejo (Caixa)”)
- `admin/pedidos.php` (via menu “Pedidos de Venda (Atacado)”)
- `admin/caixa.php` (via menu “Controle de Caixa”)
- `admin/pedido_atacado.php` (pendente)
- `admin/cpxb_gateway.php` (pendente)

#### Produtos / Estoque / XML
- `admin/consulta_estoque.php`
- `admin/importar_xml.php` [COND] visível no menu apenas para admin e `$is_essencial_ou_superior`
- `admin/configuracoes_estoque.php`
- `admin/historico_notas.php` [COND] `$is_essencial_ou_superior`

#### Financeiro
- `admin/financeiro.php` [COND] admin

#### Fiscal / Emissões (premium/essencial)
Todos abaixo são renderizados com `$requer_plano_pago=true` e `$possui_acesso=$is_essencial_ou_superior`:
- `admin/emissao_nfe.php`
- `admin/emissao_nfce.php`
- `admin/emissao_nfse.php`
- `admin/emissao_cte.php`
- `admin/emissao_mdfe.php`
- `admin/fiscal.php`

#### Assinatura / bloqueio
- `admin/planos.php`
- `admin/assinatura.php`
- `admin/minha_assinatura.php` (referido no gating, mas o arquivo não foi lido aqui)

#### Logs/Utilitários
- `admin/atualiza_notas.php` (pendente)
- `admin/monitor_cancelamentos.php` (pendente)
- `admin/imprimir.php` (pendente)
- `admin/download_nota.php` (pendente)
- `admin/gestao_fiscal.php` (pendente)
- `admin/emissao_*` arquivos são também nós de execução de transmissão.

#### Recurso de backup
- `admin/backup_NF/*`:
  - `admin/backup_NF/emissao_nfce.php`
  - `admin/backup_NF/emissao_nfe.php`
  - `admin/backup_NF/emissao_nfse.php`

#### RH / Ponto (premium)
- `admin/relatorio_ponto.php` [COND] premium
- `admin/assinatura.php` já é visto acima

---

### 4.2 Cadastro

- `cadastro/clientes.php`
- `cadastro/fornecedores.php`
- `cadastro/produtos.php`
- `cadastro/servicos.php` (pendente)
- `cadastro/funcionarios.php`
- `cadastro/veiculos.php`

#### Onboarding de empresa
- `cadastro/nova_empresa.php?plano=1|2|3`
- `cadastro/processar_empresa.php`

**Fluxo completo (cadastro -> pagamento -> login)**
1. `index.php` -> `cadastro/nova_empresa.php?plano={id}`
2. `cadastro/nova_empresa.php`:
   - UI define `$is_trial` para `plano_id===1` (trial 7 dias)
   - formulário POST -> `cadastro/processar_empresa.php`
3. `processar_empresa.php` (backend):
   - valida CPF/CNPJ, emails, senha
   - gera tokens únicos:
     - `empresas.token_hex`
     - `usuarios.token_ponto`
   - grava `empresas`:
     - plano 1: `status_assinatura='trial'` e `data_fim_teste=+7 dias`
     - plano 2/3: `status_assinatura='pendente'` e `data_fim_teste=null`
   - grava configuração fiscal padrão
   - cria usuário admin em `usuarios`
   - integra Hub Financeiro:
     - para planos 2/3: chama `solicitarCobrancaHub` e redireciona para `url_pagamento`
     - para plano 1: redireciona para `login/index.php?sucesso=1`
4. **Após pagamento** (webhook externo):
   - `api/webhook_assinatura_cpxb.php` -> `empresas.status_assinatura='ativo'`
5. Próximo acesso autenticado:
   - `login/auth.php` permite se `status_assinatura` em `['ativo','ativa','trial']`

---

### 4.3 API endpoints
- `api/webhook_assinatura_cpxb.php` (detalhado)

---

### 4.4 Login endpoints (já detalhados)
- `login/index.php` (tela login + checkout UI)
- `login/auth.php` (autentica e cria sessão única)
- `login/logout.php` (desloga)

---

### 4.5 Ponto Digital
- `ponto/index.php` (pendente)
- `admin/relatorio_ponto.php` [premium]
- `sidebar.php` gera link externo:
  - `https://erp.cpxb.com.br/ponto?codigo={token_unidade}` [COND] premium

---

### 4.6 Integração Fiscal (classes)
- `classes/SefazTransmitter.php` (pendente detalhar)

---

## 5) Fluxos Condicionais (combinando gating + menu)

### 5.1 Fluxo: usuário não autenticado tenta acessar área admin
- Tentativa -> (tela PHP qualquer que inclui `config/session.php`)
- `config/session.php` [COND] `!user_id`:
  - redirect `/login/index.php?erro=Sessão expirada...`

### 5.2 Fluxo: sessão concorrente em outro dispositivo
- `config/session.php` compara `usuarios.session_token` vs `session_id()`:
  - difere -> `session_destroy()` -> redirect login com mensagem
- comportamento complementar:
  - `login/index.php?sessao_ativa=1&email=...` oferece `force_login`.

### 5.3 Fluxo: tenant bloqueado/inadimplente/cancelado
- `config/session.php` [COND] status in `bloqueado|inadimplente|cancelada|inativo`:
  - redirect para `admin/minha_assinatura.php`
- UI adicional:
  - `sidebar.php` prepara modal upsell, mas o bloqueio principal vem do redirect no gating.

### 5.4 Fluxo: trial expira
- `sidebar.php`:
  - se `is_trial` e `trial_ends_at` < now:
    - redirect via JS para `login/logout.php?motivo=trial_expirado`
- `login/auth.php` e `login/index.php` também tratam `trial_expirado`.

### 5.5 Fluxo: tentativa de acessar módulo “Premium/Essencial” sem plano
- `sidebar.php` no renderMenuLink:
  - link vira `locked-link` e abre modal `modalPremiumGlobal`
- caso o usuário manipule URL manualmente:
  - **dependência**: endpoints devem também validar permissão (não confirmado aqui, precisa leitura dos arquivos PHP específicos).

---

## 6) Nós estáticos e storage (sem “rotas” de endpoint PHP)

- `assets/*` (CSS/JS/imagens): usados por landing/admin
- `storage/certificados/*`: certificados digitais A1
- `storage/logos/*`: logos
- `storage/ponto/*`: imagens/pontos
- `storage/xml/`:
  - local de XML importados/armazenados (pendente)

---

## 7) Mapa em forma de “fluxograma textual” (resumo)

```text
[index.php]
  -> /login/
  -> /cadastro/nova_empresa.php?plano=1|2|3

[login/index.php]
  [if sessão ativa e !trial_expirado] -> /admin/
  [else] (form login)

[login/index.php] --POST--> [login/auth.php]
  [auth ok] -> /admin/
  [auth erro] -> /login/index.php?erro=...
  [sessão concorrente sem force_login] -> /login/index.php?sessao_ativa=1&email=...

/admin/* (qualquer tela protegida)
  -> [config/session.php]
     [sem sessão] -> /login/index.php
     [token concorrente] -> /login/index.php?erro=...
     [status_assinatura bloqueado/inadimplente/cancelada/inativo]
        -> /admin/minha_assinatura.php

/ (Menu)
  [includes/sidebar.php]
    -> Render links por plano
    -> Locked links abrem modal upsell
    -> Trial expira força logout

[checkout/upgrade]
/admin/planos.php
  -> /admin/assinatura.php?upgrade={id}
/admin/assinatura.php
  [POST gerar_pagamento]
    -> Hub via solicitarCobrancaHub -> redirect url_pagamento

[Hub Financeiro (externo)]
  -> [api/webhook_assinatura_cpxb.php]
     -> empresas.status_assinatura = ativo|inadimplente|cancelada

Resultado: próximas telas protegidas aplicam gating.
```

---

## 8) Pendências para fechar “cada caminho” 100%

Para realmente listar **todas as conexões específicas (GET/POST -> próximos endpoints)** de *cada caminho*, falta ler:
- todos os `admin/*.php` (emissões, pdv, pedidos, caixa, importar_xml, financeiro, etc.)
- `login/logout.php` foi lido; faltam outros endpoints de logout/planos.
- `ponto/index.php`
- `classes/SefazTransmitter.php`

> Este documento já fecha completamente os caminhos de: **landing -> onboarding -> login**, **login -> sessão única**, **gating por assinatura**, **trial**, **menu com bloqueio por plano**, **checkout via Hub**, **webhook que muda status**.

---

## 9) Log/Segurança (pontos de controle já identificados)

- `config/config.php` define `BASE_URL` e inicializa sessão.
- `.htaccess` bloqueia `config/`, `storage/` e `api/*.php` (permitindo apenas o padrão de Rewrite por arquivo não existente).
- `config/session.php` valida sessão única e status do tenant.
- `api/webhook_assinatura_cpxb.php` valida token do Hub por header Authorization.

---

**Fim do documento**

