<?php
// Arquivo: /admin/gestao_fiscal.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

// Trava de Negócio: Somente Premium tem acesso ao Gestor Fiscal Consolidado
if ((int)$sessao_plano_id !== 2) {
    header("Location: " . BASE_URL . "/admin/index.php?erro_acesso=fiscal_premium");
    exit();
}

$db = new Database();
$conn = $db->getConnection();

// ==========================================
// API REST INTERNA (CANCELAMENTOS)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    $data = json_decode(file_get_contents('php://input'), true);
    $acao = $data['acao'] ?? '';

    if ($acao === 'cancelar_documento') {
        $id = (int)$data['id'];
        $tipo_doc = $data['tipo_doc'];
        $motivo = mb_strtoupper(trim($data['motivo'] ?? ''), 'UTF-8');

        if (mb_strlen($motivo) < 15) {
            echo json_encode(['status' => 'error', 'message' => 'A justificativa deve ter ao menos 15 caracteres (Exigência SEFAZ).']);
            exit();
        }

        try {
            $conn->beginTransaction();

            $tabela = match($tipo_doc) {
                'NFe', 'NFCe' => 'notas_fiscais',
                'CTe' => 'cte',
                'MDFe' => 'mdfe',
                default => throw new Exception("Tipo de documento desconhecido.")
            };

            // Proteção de Tenant e Status
            $stmt_doc = $conn->prepare("SELECT id, status FROM {$tabela} WHERE id = ? AND empresa_id = ?");
            $stmt_doc->execute([$id, $sessao_empresa_id]);
            $doc = $stmt_doc->fetch(PDO::FETCH_ASSOC);

            if (!$doc) throw new Exception("Documento não localizado.");
            if ($doc['status'] !== 'autorizada') throw new Exception("Apenas documentos com status 'AUTORIZADA' podem ser cancelados.");

            // Atualização de Status Interno
            $stmt_upd = $conn->prepare("UPDATE {$tabela} SET status = 'cancelada', motivo_sefaz = ? WHERE id = ? AND empresa_id = ?");
            $stmt_upd->execute(["SOLICITADO CANCELAMENTO: " . $motivo, $id, $sessao_empresa_id]);

            // Sincronização com o Financeiro (Se houver vínculo)
            if ($tabela === 'notas_fiscais') {
                $stmt_venda = $conn->prepare("SELECT nota_venda_id FROM notas_fiscais WHERE id = ?");
                $stmt_venda->execute([$id]);
                $venda_id = $stmt_venda->fetchColumn();

                if ($venda_id) {
                    $conn->prepare("UPDATE notas_venda SET status = 'cancelada' WHERE id = ? AND empresa_id = ?")->execute([$venda_id, $sessao_empresa_id]);
                }
            }

            $conn->commit();
            echo json_encode(['status' => 'success', 'message' => 'Documento cancelado com sucesso no ERP.']);
            exit();

        } catch (Exception $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
            exit();
        }
    }
}

// ==========================================
// DOWNLOAD DE XML (OTIMIZADO)
// ==========================================
if (isset($_GET['download_xml'], $_GET['tipo'], $_GET['id'])) {
    $id = (int)$_GET['id'];
    $tipo = $_GET['tipo'];
    $tabela = in_array($tipo, ['NFe', 'NFCe']) ? 'notas_fiscais' : (($tipo === 'CTe') ? 'cte' : 'mdfe');

    $stmt = $conn->prepare("SELECT chave_acesso, xml_path FROM {$tabela} WHERE id = ? AND empresa_id = ?");
    $stmt->execute([$id, $sessao_empresa_id]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($doc && !empty($doc['xml_path'])) {
        $file = __DIR__ . '/../' . $doc['xml_path'];
        if (file_exists($file)) {
            if (ob_get_level()) ob_end_clean();
            header('Content-Type: application/xml; charset=utf-8');
            header('Content-Disposition: attachment; filename="'.$doc['chave_acesso'].'.xml"');
            header('Content-Length: ' . filesize($file));
            readfile($file);
            exit();
        }
    }
    die("Erro: Arquivo físico não encontrado ou acesso negado.");
}

// Timeline de Documentos (Consolidado via Union)
$sql_timeline = "
    SELECT 'NFe' as tipo_doc, id, numero, chave_acesso, data_emissao, valor_total, status FROM notas_fiscais WHERE empresa_id = :emp_id AND modelo = '55'
    UNION ALL
    SELECT 'NFCe' as tipo_doc, id, numero, chave_acesso, data_emissao, valor_total, status FROM notas_fiscais WHERE empresa_id = :emp_id AND modelo = '65'
    UNION ALL
    SELECT 'CTe' as tipo_doc, id, numero_cte as numero, chave_acesso, data_emissao, valor_total, status FROM cte WHERE empresa_id = :emp_id
    UNION ALL
    SELECT 'MDFe' as tipo_doc, id, numero_mdfe as numero, chave_acesso, data_emissao, 0 as valor_total, status FROM mdfe WHERE empresa_id = :emp_id
    ORDER BY data_emissao DESC LIMIT 150
";

$stmt = $conn->prepare($sql_timeline);
$stmt->execute(['emp_id' => $sessao_empresa_id]);
$documentos = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestão Fiscal | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <style>
        .badge { padding: 5px 10px; border-radius: 4px; font-size: 0.7rem; font-weight: 800; color: #fff; text-transform: uppercase; min-width: 60px; text-align: center; display: inline-block; }
        .badge-nfe { background: #1976d2; }
        .badge-nfce { background: #00897b; }
        .badge-cte { background: #fbc02d; color: #000 !important; }
        .badge-mdfe { background: #6d4c41; }
        
        .status-autorizada { color: var(--success-color); font-weight: 900; }
        .status-cancelada { color: var(--danger-color); text-decoration: line-through; opacity: 0.7; }
        
        .btn-fiscal { padding: 6px 12px; border-radius: 4px; font-size: 0.75rem; font-weight: bold; text-decoration: none; border: none; cursor: pointer; transition: 0.2s; }
        .btn-xml { background: #e3f2fd; color: #1565c0; margin-right: 5px; }
        .btn-xml:hover { background: #1565c0; color: #fff; }
        .btn-cancel-action { background: #ffebee; color: #c62828; }
        .btn-cancel-action:hover { background: #c62828; color: #fff; }

        .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); display: none; justify-content: center; align-items: center; z-index: 2000; }
        .modal-content { background: #fff; padding: 30px; border-radius: 8px; width: 500px; max-width: 95%; border-top: 6px solid var(--danger-color); box-shadow: 0 10px 40px rgba(0,0,0,0.5); }
    </style>
</head>
<body>

    <header class="top-bar">
        <button id="menu-toggle" class="menu-toggle">☰</button>
        <div class="landing-brand">CPXB <span>ERP</span></div>
        <div class="user-info">
            <span><?php echo htmlspecialchars($sessao_user_nome); ?> | <?php echo htmlspecialchars($sessao_empresa_nome); ?></span>
        </div>
    </header>

    <div class="main-container">
        <?php include '../includes/sidebar.php'; ?>

        <main class="content">
            <div class="page-header">
                <div>
                    <h2>Central de Documentos Fiscais (DF-e)</h2>
                    <p style="color: var(--text-muted); margin-top: 5px;">Gerencie NFe, NFCe, CTe e MDFe em uma única timeline de auditoria.</p>
                </div>
            </div>

            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th style="width: 80px;">Tipo</th>
                            <th>Nº Doc</th>
                            <th>Data Emissão</th>
                            <th>Valor Total</th>
                            <th>Chave de Acesso</th>
                            <th>Status</th>
                            <th style="width: 160px; text-align: center;">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($documentos) > 0): ?>
                            <?php foreach ($documentos as $doc): ?>
                            <tr>
                                <td><span class="badge badge-<?php echo strtolower($doc['tipo_doc']); ?>"><?php echo $doc['tipo_doc']; ?></span></td>
                                <td><strong><?php echo str_pad($doc['numero'], 6, '0', STR_PAD_LEFT); ?></strong></td>
                                <td><?php echo date('d/m/Y H:i', strtotime($doc['data_emissao'])); ?></td>
                                <td style="font-weight: bold;">R$ <?php echo number_format($doc['valor_total'], 2, ',', '.'); ?></td>
                                <td style="font-family: monospace; font-size: 0.85rem; letter-spacing: -0.5px;"><?php echo $doc['chave_acesso']; ?></td>
                                <td class="status-<?php echo strtolower($doc['status']); ?>">
                                    <?php echo strtoupper($doc['status']); ?>
                                </td>
                                <td style="text-align: center;">
                                    <?php if ($doc['status'] === 'autorizada'): ?>
                                        <a href="?download_xml=1&tipo=<?php echo $doc['tipo_doc']; ?>&id=<?php echo $doc['id']; ?>" class="btn-fiscal btn-xml">XML</a>
                                        <button onclick="abrirModalCancel('<?php echo $doc['id']; ?>', '<?php echo $doc['tipo_doc']; ?>', '<?php echo $doc['chave_acesso']; ?>')" class="btn-fiscal btn-cancel-action">Cancelar</button>
                                    <?php else: ?>
                                        <span style="color: #999; font-size: 0.7rem;">-</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="7" style="text-align: center; padding: 50px; color: #999;">Nenhum documento fiscal localizado na base.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </main>
    </div>

    <!-- Modal Cancelamento SEFAZ -->
    <div class="modal-overlay" id="modalCancel">
        <div class="modal-content">
            <h3 style="color: var(--danger-color); margin-bottom: 10px;">Solicitar Cancelamento</h3>
            <p id="labelDoc" style="font-weight: bold; font-size: 0.9rem; margin-bottom: 20px; color: #555;"></p>
            
            <div class="form-group">
                <label>Justificativa (Mínimo 15 caracteres) *</label>
                <textarea id="txtMotivo" class="form-control" rows="4" placeholder="Descreva o motivo real do cancelamento para a fiscalização..."></textarea>
            </div>
            
            <div style="display: flex; gap: 10px; margin-top: 25px; justify-content: flex-end;">
                <button onclick="fecharModalCancel()" class="btn-action btn-action-auto" style="background: #eee; color: #333;">Desistir</button>
                <button onclick="processarCancelamento()" class="btn-action btn-action-auto" style="background: var(--danger-color);" id="btnConfirmar">Confirmar na SEFAZ</button>
            </div>
        </div>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        let payloadCancel = {};

        function abrirModalCancel(id, tipo, chave) {
            payloadCancel = { id, tipo_doc: tipo };
            document.getElementById('labelDoc').innerText = tipo + " | Chave: " + chave;
            document.getElementById('modalCancel').style.display = 'flex';
            document.getElementById('txtMotivo').focus();
        }

        function fecharModalCancel() {
            document.getElementById('modalCancel').style.display = 'none';
            document.getElementById('txtMotivo').value = '';
        }

        async function processarCancelamento() {
            const motivo = document.getElementById('txtMotivo').value;
            if (motivo.length < 15) {
                alert("A justificativa de cancelamento deve ser detalhada (mínimo 15 caracteres).");
                return;
            }

            const btn = document.getElementById('btnConfirmar');
            btn.disabled = true;
            btn.innerText = "Processando...";

            try {
                const response = await fetch('gestao_fiscal.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ ...payloadCancel, acao: 'cancelar_documento', motivo })
                });
                const result = await response.json();

                if (result.status === 'success') {
                    alert(result.message);
                    window.location.reload();
                } else {
                    alert("Erro: " + result.message);
                    btn.disabled = false;
                    btn.innerText = "Confirmar na SEFAZ";
                }
            } catch (e) {
                alert("Falha crítica de comunicação com o servidor.");
                btn.disabled = false;
                btn.innerText = "Confirmar na SEFAZ";
            }
        }

        // Fecha modal no ESC
        window.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') fecharModalCancel();
        });
    </script>
</body>
</html>