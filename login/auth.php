<?php
// Arquivo: /login/auth.php
session_start();

require_once '../config/config.php';
require_once '../config/database.php';

// Proteção contra acesso indevido por GET
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: " . BASE_URL . "/login/index.php");
    exit();
}

// Sanitização de Entrada
$email = filter_var(strtolower(trim($_POST['email'])), FILTER_VALIDATE_EMAIL);
$senha = $_POST['senha'] ?? '';
$force_login = isset($_POST['force_login']) ? $_POST['force_login'] : '0';

if (!$email || empty($senha)) {
    header("Location: " . BASE_URL . "/login/index.php?erro=" . urlencode("Dados inválidos. Preencha e-mail e senha."));
    exit();
}

try {
    $db = new Database();
    $conn = $db->getConnection();

    // Busca o usuário e os dados do Tenant (Empresa) em uma única query
    $sql = "
        SELECT 
            u.id as user_id, 
            u.empresa_id, 
            u.nome as user_nome, 
            u.senha_hash, 
            u.nivel_permissao, 
            u.status as user_status,
            u.session_token,
            u.ultima_atividade,
            e.plano_id, 
            e.status_assinatura, 
            e.data_fim_teste,
            e.nome_razao_social 
        FROM usuarios u 
        INNER JOIN empresas e ON u.empresa_id = e.id 
        WHERE u.email = ? 
        LIMIT 1
    ";
            
    $stmt = $conn->prepare($sql);
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    // Valida a existência do usuário e verifica o Hash da Senha
    if ($user && password_verify($senha, $user['senha_hash'])) {
        
        // Trava 1: Funcionário Inativo/Demitido
        if (strtolower($user['user_status']) !== 'ativo') {
            header("Location: " . BASE_URL . "/login/index.php?erro=" . urlencode("Seu usuário foi desativado. Contate o administrador."));
            exit();
        }

        // Trava 2: Empresa Cancelada/Inadimplente
        $status_empresa = strtolower(trim($user['status_assinatura']));
        if (!in_array($status_empresa, ['ativo', 'ativa', 'trial'])) {
            header("Location: " . BASE_URL . "/login/index.php?erro=" . urlencode("Assinatura suspensa. Contate o suporte do CPXB ERP."));
            exit();
        }

        // Trava 3: Verificação de Sessão Única Concorrente (Se não forçou a derrubada)
        $sessao_valida = false;
        if (!empty($user['session_token']) && strtotime($user['ultima_atividade']) >= strtotime('-30 minutes')) {
            $sessao_valida = true;
        }

        if ($sessao_valida && $force_login !== '1') {
            // Sessão está ativa. Redireciona de volta exibindo a opção de derrubar.
            header("Location: " . BASE_URL . "/login/index.php?sessao_ativa=1&email=" . urlencode($email));
            exit();
        }

        // Previne Session Fixation (Segurança)
        session_regenerate_id(true);
        $novo_token = session_id();

        // Salva o novo token no banco (Isso invalida automaticamente a sessão em outro dispositivo)
        $conn->prepare("UPDATE usuarios SET session_token = ?, ultima_atividade = NOW() WHERE id = ?")
             ->execute([$novo_token, $user['user_id']]);

        // ALIMENTAÇÃO DA SESSÃO
        $_SESSION['user_id']      = $user['user_id'];
        $_SESSION['empresa_id']   = $user['empresa_id'];
        $_SESSION['user_nome']    = $user['user_nome'];
        $_SESSION['user_nivel']   = strtolower($user['nivel_permissao']);
        $_SESSION['plano_id']     = $user['plano_id'];
        $_SESSION['empresa_nome'] = $user['nome_razao_social'];

        // Trava 4: Verificação de Validade do Plano Trial pós-autenticação
        if ($status_empresa === 'trial') {
            if (!empty($user['data_fim_teste']) && strtotime($user['data_fim_teste']) < time()) {
                session_write_close();
                // Redireciona para a interface visual de checkout, mas agora ele ESTÁ LOGADO
                header("Location: " . BASE_URL . "/login/index.php?trial_expirado=1");
                exit();
            }
        }

        session_write_close();
        // Redireciona para o Painel Administrativo (Acesso Liberado)
        header("Location: " . BASE_URL . "/admin/");
        exit();

    } else {
        header("Location: " . BASE_URL . "/login/index.php?erro=" . urlencode("E-mail ou senha incorretos."));
        exit();
    }

} catch (PDOException $e) {
    error_log("Erro Crítico no Auth: " . $e->getMessage());
    header("Location: " . BASE_URL . "/login/index.php?erro=" . urlencode("Erro de comunicação com o servidor."));
    exit();
}
?>