<?php
// Arquivo: /admin/monitor_cancelamentos.php
// Este script deve ser executado via Cron Job a cada 5 minutos
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Ajuste o caminho dos requires conforme a localização do script
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

$db = new Database();
$conn = $db->getConnection();

// ==============================================================================
// ROTINA DE AUTO-REPARO (Self-Healing)
// Garante a coluna de controle para não devolvermos o estoque duas vezes
// ==============================================================================
try {
    $conn->exec("ALTER TABLE notas_fiscais ADD COLUMN estorno_processado TINYINT(1) DEFAULT 0 COMMENT '0 = Nao, 1 = Sim'");
} catch (PDOException $e) {
    // A coluna já existe, segue o fluxo
}

echo "Iniciando monitoramento de notas canceladas...\n";

// 1. Busca todas as notas canceladas (55 ou 65) que ainda não tiveram o estoque devolvido
$stmt = $conn->prepare("
    SELECT id, empresa_id, pedido_id, nota_venda_id, modelo, numero 
    FROM notas_fiscais 
    WHERE status = 'cancelada' 
      AND modelo IN ('55', '65') 
      AND estorno_processado = 0
");
$stmt->execute();
$notas_canceladas = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (count($notas_canceladas) === 0) {
    echo "Nenhuma nota fiscal pendente de estorno encontrada.\n";
    exit();
}

$qtd_processadas = 0;

// PREPARES REUTILIZÁVEIS PARA PERFORMANCE
$stmt_upd_estoque = $conn->prepare("UPDATE produtos SET estoque_atual = estoque_atual + ? WHERE id = ? AND empresa_id = ?");
$stmt_log_estoque = $conn->prepare("INSERT INTO estoque_logs (empresa_id, produto_id, usuario_id, quantidade_anterior, quantidade_nova, motivo, data_hora) VALUES (?, ?, ?, ?, ?, ?, NOW())");
$stmt_fin_cancel  = $conn->prepare("UPDATE financeiro_contas SET status = 'cancelado' WHERE (nota_fiscal_id = ?) OR (origem = 'venda_pdv' AND vinculo_id = ?) OR (origem = 'pedido_venda' AND vinculo_id = ?)");
$stmt_mark_done   = $conn->prepare("UPDATE notas_fiscais SET estorno_processado = 1 WHERE id = ?");

foreach ($notas_canceladas as $nota) {
    $nf_id      = $nota['id'];
    $empresa_id = $nota['empresa_id'];
    $modelo     = $nota['modelo'];
    $numero_nf  = $nota['numero'];
    
    echo "Processando estorno da NF-e/NFC-e #" . $numero_nf . " (ID: $nf_id)...\n";

    try {
        $conn->beginTransaction();

        $itens = [];
        $usuario_origem = 1; // Fallback
        
        // ==========================================
        // SE FOR NFC-e (MODELO 65 - ORIGEM PDV)
        // ==========================================
        if ($modelo === '65' && !empty($nota['nota_venda_id'])) {
            $nv_id = $nota['nota_venda_id'];
            
            // Pega o usuário e atualiza a venda para cancelada
            $stmt_nv = $conn->prepare("SELECT usuario_id FROM notas_venda WHERE id = ?");
            $stmt_nv->execute([$nv_id]);
            $usuario_origem = $stmt_nv->fetchColumn() ?: 1;
            
            $conn->prepare("UPDATE notas_venda SET status = 'cancelada' WHERE id = ?")->execute([$nv_id]);

            // Pega os itens
            $stmt_it = $conn->prepare("SELECT produto_id, quantidade FROM notas_venda_itens WHERE nota_venda_id = ?");
            $stmt_it->execute([$nv_id]);
            $itens = $stmt_it->fetchAll(PDO::FETCH_ASSOC);
        } 
        // ==========================================
        // SE FOR NF-e (MODELO 55 - ORIGEM PEDIDO)
        // ==========================================
        elseif ($modelo === '55' && !empty($nota['pedido_id'])) {
            $ped_id = $nota['pedido_id'];
            
            // Pega o usuário e atualiza o pedido para cancelado
            $stmt_ped = $conn->prepare("SELECT usuario_id FROM pedidos_venda WHERE id = ?");
            $stmt_ped->execute([$ped_id]);
            $usuario_origem = $stmt_ped->fetchColumn() ?: 1;
            
            $conn->prepare("UPDATE pedidos_venda SET status = 'cancelado' WHERE id = ?")->execute([$ped_id]);

            // Pega os itens
            $stmt_it = $conn->prepare("SELECT produto_id, quantidade FROM pedidos_venda_itens WHERE pedido_id = ?");
            $stmt_it->execute([$ped_id]);
            $itens = $stmt_it->fetchAll(PDO::FETCH_ASSOC);
        }

        // ==========================================
        // ROTINA DE DEVOLUÇÃO AO ESTOQUE
        // ==========================================
        foreach ($itens as $item) {
            $produto_id = $item['produto_id'];
            $qtd_devolver = (float)$item['quantidade'];

            // 1. Pega estoque atual para o Log
            $stmt_prod = $conn->prepare("SELECT estoque_atual FROM produtos WHERE id = ? AND empresa_id = ?");
            $stmt_prod->execute([$produto_id, $empresa_id]);
            $estoque_atual = (float)$stmt_prod->fetchColumn();

            // 2. Devolve a quantidade
            $stmt_upd_estoque->execute([$qtd_devolver, $produto_id, $empresa_id]);

            // 3. Registra na Auditoria
            $motivo = "ESTORNO NF " . ($modelo == '55' ? 'NFe' : 'NFCe') . " #" . $numero_nf . " CANCELADA";
            $estoque_novo = $estoque_atual + $qtd_devolver;
            $stmt_log_estoque->execute([
                $empresa_id, 
                $produto_id, 
                $usuario_origem, 
                $estoque_atual, 
                $estoque_novo, 
                $motivo
            ]);
        }

        // ==========================================
        // CANCELAR TÍTULOS FINANCEIROS
        // ==========================================
        // Cancela títulos gerados pelo PDV, pelo Pedido ou diretamente pela NF
        $vinculo_pdv = !empty($nota['nota_venda_id']) ? $nota['nota_venda_id'] : 0;
        $vinculo_ped = !empty($nota['pedido_id']) ? $nota['pedido_id'] : 0;
        $stmt_fin_cancel->execute([$nf_id, $vinculo_pdv, $vinculo_ped]);

        // ==========================================
        // FINALIZAR PROCESSO DESTA NOTA
        // ==========================================
        $stmt_mark_done->execute([$nf_id]);
        
        $conn->commit();
        $qtd_processadas++;
        echo "--> Sucesso: Estoque devolvido e financeiro estornado.\n";

    } catch (Exception $e) {
        $conn->rollBack();
        echo "--> ERRO ao processar nota ID {$nf_id}: " . $e->getMessage() . "\n";
    }
}

echo "Processamento concluído. Notas estornadas com sucesso: $qtd_processadas.\n";
?>