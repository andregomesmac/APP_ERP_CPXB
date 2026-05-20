<?php
// Arquivo: /login/logout.php
require_once '../config/config.php';

session_start();

// 1. Esvazia o array da sessão na memória
$_SESSION = array();

// 2. Destrói o cookie de rastreamento do navegador (Segurança de endpoint)
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}

// 3. Elimina os arquivos físicos da sessão no servidor
session_destroy();

// 4. Blindagem contra o botão "Voltar" do navegador (Impede leitura de cache local)
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

// 5. Redirecionamento limpo
header("Location: " . BASE_URL . "/login/");
exit();
?>