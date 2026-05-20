<?php
// Arquivo: /config/session.php

// Previne erro de "session already started" caso config.php já tenha iniciado
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 1. Validação de segurança primária: Expulsa se não houver sessão ativa
if (!isset($_SESSION['user_id']) || empty($_SESSION['user_id'])) {
    header("Location: " . BASE_URL . "/login/index.php?erro=" . urlencode("Sessão expirada ou acesso negado."));
    exit();
}

require_once __DIR__ . '/database.php';

try {
    $db_sess = new Database();
    $conn_sess = $db_sess->getConnection();
    
    // 2. Validação de Sessão Única (Verifica se outro aparelho fez login)
    $token_atual = session_id();
    
    $stmt_sessao = $conn_sess->prepare("SELECT session_token FROM usuarios WHERE id = ?");
    $stmt_sessao->execute([$_SESSION['user_id']]);
    $token_banco = $stmt_sessao->fetchColumn();

    // Se o token do banco for diferente do navegador atual, derruba o usuário localmente.
    if ($token_banco !== $token_atual) {
        session_destroy();
        header("Location: " . BASE_URL . "/login/index.php?erro=" . urlencode("Sua sessão foi encerrada porque sua conta foi acessada em outro dispositivo."));
        exit();
    }

    // Se estiver tudo ok, renova a validade da última atividade do usuário
    $conn_sess->prepare("UPDATE usuarios SET ultima_atividade = NOW() WHERE id = ?")->execute([$_SESSION['user_id']]);

    // 3. Verificação de Pulso do Tenant (Status da Assinatura via Hub)
    $stmt_check = $conn_sess->prepare("SELECT status_assinatura FROM empresas WHERE id = ? LIMIT 1");
    $stmt_check->execute([$_SESSION['empresa_id']]);
    $tenant_status = $stmt_check->fetch(PDO::FETCH_ASSOC);

    if (!$tenant_status) {
        // Empresa foi deletada fisicamente do banco
        header("Location: " . BASE_URL . "/login/logout.php");
        exit();
    }

    // Controle de roteamento para evitar loop infinito
    $pagina_atual = basename($_SERVER['PHP_SELF']);
    $url_pagamento = BASE_URL . "/admin/minha_assinatura.php"; 

    $bloqueado = false;
    
    // Regras de Bloqueio (Lendo do status_assinatura)
    $status_atual = strtolower($tenant_status['status_assinatura']);
    if (in_array($status_atual, ['bloqueado', 'inadimplente', 'cancelada', 'inativo'])) {
        $bloqueado = true;
    }

    // Intercepta e redireciona para a tela financeira se estiver bloqueado
    if ($bloqueado && !in_array($pagina_atual, ['minha_assinatura.php', 'logout.php'])) {
        header("Location: " . $url_pagamento);
        exit();
    }

} catch (PDOException $e) {
    // Imprime o erro real no log e na tela para não ficar uma página branca silenciosa
    error_log("Erro de Sessão: " . $e->getMessage());
    die("Erro crítico na verificação de pulso do Tenant. Contate o suporte.");
}

// 4. Extração do contexto do Tenant e Usuário para uso global nas views (Blindado para PHP 8+)
$sessao_user_id      = $_SESSION['user_id'] ?? null;
$sessao_user_nome    = $_SESSION['user_nome'] ?? '';
$sessao_user_nivel   = $_SESSION['user_nivel'] ?? ''; 
$sessao_empresa_id   = $_SESSION['empresa_id'] ?? null;
$sessao_empresa_nome = $_SESSION['empresa_nome'] ?? '';
$sessao_plano_id     = $_SESSION['plano_id'] ?? null;
?>