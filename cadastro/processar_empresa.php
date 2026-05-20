<?php
// Arquivo: /cadastro/processar_empresa.php
require_once '../config/config.php';
require_once '../config/database.php';
require_once '../config/functions.php'; // Hub Financeiro

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: " . BASE_URL . "/cadastro/nova_empresa.php");
    exit();
}

// ==========================================
// FUNÇÕES DE VALIDAÇÃO BACKEND
// ==========================================
function is_cpf($cpf) {
    $cpf = preg_replace('/[^0-9]/', '', $cpf);
    if (strlen($cpf) != 11 || preg_match('/(\d)\1{10}/', $cpf)) return false;
    for ($t = 9; $t < 11; $t++) {
        for ($d = 0, $c = 0; $c < $t; $c++) $d += $cpf[$c] * (($t + 1) - $c);
        $d = ((10 * $d) % 11) % 10;
        if ($cpf[$c] != $d) return false;
    }
    return true;
}

function is_cnpj($cnpj) {
    $cnpj = preg_replace('/[^0-9]/', '', $cnpj);
    if (strlen($cnpj) != 14 || preg_match('/(\d)\1{13}/', $cnpj)) return false;
    for ($i = 0, $j = 5, $soma = 0; $i < 12; $i++) {
        $soma += $cnpj[$i] * $j;
        $j = ($j == 2) ? 9 : $j - 1;
    }
    $resto = $soma % 11;
    if ($cnpj[12] != ($resto < 2 ? 0 : 11 - $resto)) return false;
    for ($i = 0, $j = 6, $soma = 0; $i < 13; $i++) {
        $soma += $cnpj[$i] * $j;
        $j = ($j == 2) ? 9 : $j - 1;
    }
    $resto = $soma % 11;
    return $cnpj[13] == ($resto < 2 ? 0 : 11 - $resto);
}

// Gerador de Token Alfadecimal de 4 dígitos
function gerarTokenAlfadecimal() {
    $caracteres = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $token = '';
    for ($i = 0; $i < 4; $i++) {
        $token .= $caracteres[random_int(0, strlen($caracteres) - 1)];
    }
    return $token;
}

// ==========================================
// RECEBIMENTO E PADRONIZAÇÃO RÍGIDA
// ==========================================
$plano_id = (int)$_POST['plano_id'];
$cpf_cnpj = preg_replace('/[^0-9]/', '', $_POST['cpf_cnpj'] ?? '');
$tipo_pessoa = (strlen($cpf_cnpj) > 11) ? 'J' : 'F';

if ($tipo_pessoa === 'J' && !is_cnpj($cpf_cnpj)) {
    header("Location: " . BASE_URL . "/cadastro/nova_empresa.php?erro=1&plano={$plano_id}&msg=" . urlencode("CNPJ Inválido. Verifique os dígitos."));
    exit();
}
if ($tipo_pessoa === 'F' && !is_cpf($cpf_cnpj)) {
    header("Location: " . BASE_URL . "/cadastro/nova_empresa.php?erro=1&plano={$plano_id}&msg=" . urlencode("CPF Inválido. Verifique os dígitos."));
    exit();
}

// REGRA: Tudo Maiúsculo (Backend Hardcoded para segurança)
$nome_razao_social = mb_strtoupper(trim($_POST['nome_razao_social'] ?? ''), 'UTF-8');
$rua               = mb_strtoupper(trim($_POST['rua'] ?? ''), 'UTF-8');
$numero            = mb_strtoupper(trim($_POST['numero'] ?? ''), 'UTF-8');
$bairro            = mb_strtoupper(trim($_POST['bairro'] ?? ''), 'UTF-8');
$cidade            = mb_strtoupper(trim($_POST['cidade'] ?? ''), 'UTF-8');
$estado            = mb_strtoupper(trim($_POST['estado'] ?? ''), 'UTF-8');
$nome_admin        = mb_strtoupper(trim($_POST['nome_admin'] ?? ''), 'UTF-8');

// REGRA: E-mails estritamente minúsculos
$email_empresa     = filter_var(strtolower(trim($_POST['email_empresa'] ?? '')), FILTER_VALIDATE_EMAIL);
$email_admin       = filter_var(strtolower(trim($_POST['email_admin'] ?? '')), FILTER_VALIDATE_EMAIL);

if (!$email_empresa || !$email_admin) {
    header("Location: " . BASE_URL . "/cadastro/nova_empresa.php?erro=1&plano={$plano_id}&msg=" . urlencode("Formato de E-mail corporativo ou do gestor inválido."));
    exit();
}

// Numéricos puros
$telefone          = preg_replace('/[^0-9]/', '', $_POST['telefone'] ?? '');
$cep               = preg_replace('/[^0-9]/', '', $_POST['cep'] ?? '');
$cpf_admin         = preg_replace('/[^0-9]/', '', $_POST['cpf_admin'] ?? '');

if (!is_cpf($cpf_admin)) {
    header("Location: " . BASE_URL . "/cadastro/nova_empresa.php?erro=1&plano={$plano_id}&msg=" . urlencode("CPF do Gestor (Administrador) é inválido."));
    exit();
}

// REGRA: Validação e Confirmação de Senha
$senha_admin = $_POST['senha_admin'] ?? '';
$senha_confirmacao = $_POST['senha_admin_confirmacao'] ?? '';

if (empty($senha_admin) || strlen($senha_admin) < 6) {
    header("Location: " . BASE_URL . "/cadastro/nova_empresa.php?erro=1&plano={$plano_id}&msg=" . urlencode("A senha deve ter no mínimo 6 caracteres."));
    exit();
}

if ($senha_admin !== $senha_confirmacao) {
    header("Location: " . BASE_URL . "/cadastro/nova_empresa.php?erro=1&plano={$plano_id}&msg=" . urlencode("As senhas não conferem. Digite novamente."));
    exit();
}

$senha_hash = password_hash($senha_admin, PASSWORD_BCRYPT);

try {
    $db = new Database();
    $conn = $db->getConnection();
    
    // ==========================================
    // MOTOR DE GERAÇÃO E CHECAGEM DE TOKENS (Prevenção de Colisão)
    // ==========================================
    $token_empresa_gerado = false;
    $token_hex_empresa = '';
    while (!$token_empresa_gerado) {
        $token_hex_empresa = gerarTokenAlfadecimal();
        $stmt_check = $conn->prepare("SELECT id FROM empresas WHERE token_hex = ?");
        $stmt_check->execute([$token_hex_empresa]);
        if (!$stmt_check->fetch()) {
            $token_empresa_gerado = true;
        }
    }

    $token_admin_gerado = false;
    $token_ponto_admin = '';
    while (!$token_admin_gerado) {
        $token_ponto_admin = gerarTokenAlfadecimal();
        $stmt_check = $conn->prepare("SELECT id FROM usuarios WHERE token_ponto = ?");
        $stmt_check->execute([$token_ponto_admin]);
        if (!$stmt_check->fetch()) {
            $token_admin_gerado = true;
        }
    }

    $conn->beginTransaction();

    // ==========================================
    // INSERÇÃO DA EMPRESA (COM REGRA DE BLOQUEIO)
    // ==========================================
    // O Plano 1 ganha status 'trial' e recebe 7 dias em data_fim_teste.
    // Os Planos 2 (Premium) e 3 (Essencial) entram como 'pendente' e forçam pagamento.
    if ($plano_id === 1) {
        $status_assinatura = 'trial';
        $data_fim_teste = date('Y-m-d H:i:s', strtotime('+7 days'));
    } else {
        $status_assinatura = 'pendente';
        $data_fim_teste = null;
    }

    $sql_empresa = "INSERT INTO empresas (plano_id, token_hex, tipo_pessoa, cpf_cnpj, nome_razao_social, email, telefone, cep, rua, numero, bairro, cidade, estado, status_assinatura, data_fim_teste) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    $stmt_emp = $conn->prepare($sql_empresa);
    $stmt_emp->execute([$plano_id, $token_hex_empresa, $tipo_pessoa, $cpf_cnpj, $nome_razao_social, $email_empresa, $telefone, $cep, $rua, $numero, $bairro, $cidade, $estado, $status_assinatura, $data_fim_teste]);
    $empresa_id = $conn->lastInsertId();

    // 2. Configuração Fiscal Padrão (Simples Nacional)
    $stmt_fisc = $conn->prepare("INSERT INTO configuracoes_fiscais (empresa_id, regime_tributario) VALUES (?, 1)");
    $stmt_fisc->execute([$empresa_id]);

    // 3. Usuário Administrador
    $stmt_usr = $conn->prepare("INSERT INTO usuarios (empresa_id, token_ponto, nome, email, senha_hash, nivel_permissao, cpf, status) VALUES (?, ?, ?, ?, ?, 'admin', ?, 'ativo')");
    $stmt_usr->execute([$empresa_id, $token_ponto_admin, $nome_admin, $email_admin, $senha_hash, $cpf_admin]);

    $conn->commit();

    // ==========================================
    // 4. Integração Hub Financeiro
    // ==========================================
    // Define valores baseados no plano escolhido
    if ($plano_id === 2) {
        $valor_plano = 197.00;
        $nome_plano_txt = "Premium";
    } elseif ($plano_id === 3) {
        $valor_plano = 157.00;
        $nome_plano_txt = "Essencial";
    } else {
        $valor_plano = 97.00;
        $nome_plano_txt = "Starter";
    }

    $dados_hub = [
        'id'           => $empresa_id,
        'razao_social' => $nome_razao_social,
        'email'        => $email_empresa,
        'cnpj'         => $cpf_cnpj
    ];

    // Gera a fatura obrigatória apenas para os planos Pagos (Premium = 2, Essencial = 3)
    if (in_array($plano_id, [2, 3]) && function_exists('solicitarCobrancaHub')) {
        $resposta_hub = solicitarCobrancaHub($dados_hub, $valor_plano, "Assinatura Inicial - Plano " . $nome_plano_txt);
        
        $url_pagamento = null;
        if (isset($resposta_hub['body']) && is_array($resposta_hub['body'])) {
            $url_pagamento = $resposta_hub['body']['url_pagamento'] ?? $resposta_hub['body']['invoiceUrl'] ?? null;
        }

        if (!empty($url_pagamento)) {
            header("Location: " . $url_pagamento);
            exit();
        }
    }

    // Se for Trial ou se a API de pagamento falhar em gerar URL, manda pro Login
    header("Location: " . BASE_URL . "/login/index.php?sucesso=1");
    exit();

} catch (PDOException $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    
    $erro_code = $e->getCode();
    $erro_msg = $e->getMessage();
    error_log("Erro no Onboarding (SQL): " . $erro_msg);
    
    if ($erro_code == 23000) { 
        $msg_tela = "Erro: Este CPF/CNPJ ou E-mail já possui cadastro no sistema.";
    } else {
        $msg_tela = "Erro interno no banco de dados. " . $erro_msg;
    }
    
    header("Location: " . BASE_URL . "/cadastro/nova_empresa.php?erro=1&plano={$plano_id}&msg=" . urlencode($msg_tela));
    exit();
}
?>