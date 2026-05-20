<?php
// Arquivo: /config/config.php

// Proteção estrita contra acesso direto via URL no navegador
if (basename($_SERVER['PHP_SELF']) === basename(__FILE__)) {
    header("HTTP/1.0 403 Forbidden");
    exit("Acesso Negado ao Core do Sistema.");
}

// Constante de roteamento base
define('BASE_URL', 'https://erp.cpxb.com.br');

// Credenciais do Banco de Dados (cPanel)
// ALERTA DE SEGURANÇA: Evite comitar este arquivo em repositórios (Git) contendo a senha de produção.
define('DB_HOST', 'localhost');
define('DB_NAME', 'hg5feb70_erp_cpxb');
define('DB_USER', 'hg5feb70_andregomesmac');
define('DB_PASS', '@Gm860510');

// Integração com HUB Financeiro CPXB (Roteamento Centralizado)
define('SISTEMA_PREFIXO', 'CPXB');
define('HUB_API_URL', 'https://financeiro.cpxb.com.br/api/gateway.php');
define('HUB_AUTH_TOKEN', 'CPXB_SECURE_2026');

// Configuração de fuso horário para o estado do ES
date_default_timezone_set('America/Sao_Paulo');

// Início da sessão global blindado
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Omissão intencional da tag de fechamento "? >" 
// Previne a injeção acidental de espaços em branco nulos que causam o erro "Headers already sent".