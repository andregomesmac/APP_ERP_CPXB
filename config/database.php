<?php
// Arquivo: /config/database.php
require_once 'config.php';

class Database {
    // Propriedade estática para armazenar a instância única da conexão
    private static $conn = null;

    public function getConnection() {
        // Se a conexão ainda não foi aberta nesta requisição, ele conecta
        if (self::$conn === null) {
            try {
                self::$conn = new PDO(
                    "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", 
                    DB_USER, 
                    DB_PASS
                );
                
                // Configurações rigorosas de segurança e performance
                self::$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                self::$conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
                self::$conn->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
                
                // Previne travamento de interface caso o banco sofra um pico de lentidão (Timeout de 15s)
                self::$conn->setAttribute(PDO::ATTR_TIMEOUT, 15);
                
            } catch(PDOException $exception) {
                // Grava o erro real no log do servidor de forma silenciosa
                error_log("Erro Crítico PDO: " . $exception->getMessage());
                // Trava a execução com uma mensagem genérica (Prevenção contra vazamento de dados de acesso)
                die("Falha de comunicação com o servidor de dados. Tente novamente em alguns instantes.");
            }
        }

        // Retorna a conexão existente
        return self::$conn;
    }
}
?>