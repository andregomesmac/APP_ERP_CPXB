<?php
// Arquivo: /cadastro/servicos.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$db = new Database();
$conn = $db->getConnection();
$msg_feedback = '';

// ==========================================
// FUNÇÕES DE HIGIENIZAÇÃO NUMÉRICA (FLOAT)
// ==========================================
function sanitizarFloat($valor) {
    if (empty($valor)) return 0.00;
    if (strpos($valor, '.') !== false && strpos($valor, ',') === false) {
        return (float)$valor;
    }
    $valor = str_replace('.', '', $valor);
    $valor = str_replace(',', '.', $valor);
    return (float)$valor;
}

// ==========================================
// PROCESSAMENTO DO CRUD (BACKEND)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? '';

    if ($acao === 'salvar') {
        $id = !empty($_POST['id']) ? (int)$_POST['id'] : null;
        
        $codigo_interno = mb_strtoupper(trim($_POST['codigo_interno']), 'UTF-8');
        $descricao = mb_strtoupper(trim($_POST['descricao']), 'UTF-8');
        $valor = sanitizarFloat($_POST['valor']);
        
        $codigo_lc116 = preg_replace('/[^0-9.]/', '', $_POST['codigo_lc116']);
        $cnae = preg_replace('/[^0-9]/', '', $_POST['cnae']);
        $aliquota_iss = sanitizarFloat($_POST['aliquota_iss']);
        $retem_iss = isset($_POST['retem_iss']) && $_POST['retem_iss'] === '1' ? 1 : 0;

        try {
            if ($id) {
                // UPDATE
                $sql = "UPDATE servicos SET codigo_interno=?, descricao=?, valor=?, codigo_lc116=?, cnae=?, aliquota_iss=?, retem_iss=? WHERE id=? AND empresa_id=?";
                $stmt = $conn->prepare($sql);
                $stmt->execute([$codigo_interno, $descricao, $valor, $codigo_lc116, $cnae, $aliquota_iss, $retem_iss, $id, $sessao_empresa_id]);
                $msg_feedback = "<div class='alert-success'>Serviço atualizado com sucesso.</div>";
            } else {
                // INSERT
                $sql = "INSERT INTO servicos (empresa_id, codigo_interno, descricao, valor, codigo_lc116, cnae, aliquota_iss, retem_iss, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'ativo')";
                $stmt = $conn->prepare($sql);
                $stmt->execute([$sessao_empresa_id, $codigo_interno, $descricao, $valor, $codigo_lc116, $cnae, $aliquota_iss, $retem_iss]);
                $msg_feedback = "<div class='alert-success'>Serviço cadastrado com sucesso.</div>";
            }
        } catch (PDOException $e) {
            error_log("Erro ao salvar serviço: " . $e->getMessage());
            $msg_feedback = "<div class='alert-error'>Erro Crítico SQL: " . $e->getMessage() . "</div>";
        }
    } elseif ($acao === 'excluir') {
        $id_excluir = (int)$_POST['id_excluir'];
        try {
            $stmt = $conn->prepare("UPDATE servicos SET status = 'inativo' WHERE id=? AND empresa_id=?");
            $stmt->execute([$id_excluir, $sessao_empresa_id]);
            $msg_feedback = "<div class='alert-success'>Serviço inativado com sucesso.</div>";
        } catch (PDOException $e) {
            $msg_feedback = "<div class='alert-error'>Erro ao inativar o serviço.</div>";
        }
    }
}

$stmt_lista = $conn->prepare("SELECT * FROM servicos WHERE empresa_id = ? AND (status = 'ativo' OR status IS NULL) ORDER BY descricao ASC");
$stmt_lista->execute([$sessao_empresa_id]);
$servicos = $stmt_lista->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cadastro de Serviços | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <style>
        * { box-sizing: border-box; }
        
        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 2px solid var(--border-color); padding-bottom: 10px; flex-wrap: wrap; gap: 15px; }
        .page-header h2 { color: var(--cpxb-blue); margin: 0; }
        
        .btn-action { background: var(--cpxb-blue); color: #fff; padding: 10px 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; width: 100%; text-align: center; transition: 0.3s; }
        .btn-action:hover { background: var(--cpxb-black); }
        .btn-action-auto { width: auto; }
        
        .btn-danger { background: var(--cpxb-pink); color: #fff; padding: 6px 12px; border: none; border-radius: 4px; cursor: pointer; font-size: 0.85rem; font-weight: bold; }
        .btn-edit { background: #2e7d32; color: #fff; padding: 6px 12px; border: none; border-radius: 4px; cursor: pointer; font-size: 0.85rem; margin-right: 5px; font-weight: bold; }
        
        .table-responsive { width: 100%; overflow-x: auto; background: #fff; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.05); }
        .data-table { width: 100%; min-width: 800px; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 12px 15px; border-bottom: 1px solid var(--border-color); text-align: left; }
        .data-table th { background: var(--cpxb-black); color: var(--cpxb-white); font-size: 0.9rem; text-transform: uppercase; }
        .data-table tr:hover { background: #f9f9f9; }
        
        .form-panel { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); margin-bottom: 20px; display: none; border-top: 4px solid var(--cpxb-blue); }
        .form-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; }
        .form-group { display: flex; flex-direction: column; }
        .form-group.span-2 { grid-column: span 2; }
        .form-group label { font-weight: bold; margin-bottom: 5px; font-size: 0.9rem; color: #333; }
        
        .form-control { padding: 10px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 1rem; width: 100%; transition: 0.3s; }
        .form-control:focus { border-color: var(--cpxb-blue); outline: none; box-shadow: 0 0 5px rgba(21, 101, 192, 0.2); }
        .uppercase { text-transform: uppercase; }
        
        .section-title { grid-column: 1 / -1; font-size: 1.1rem; color: var(--cpxb-blue); margin-top: 15px; border-bottom: 1px solid #eee; padding-bottom: 5px; font-weight: bold; }
        .action-buttons { grid-column: 1 / -1; display: flex; gap: 10px; margin-top: 15px; border-top: 1px solid #eee; padding-top: 15px; }

        .alert-success { background: #e8f5e9; color: #2e7d32; padding: 15px; border-radius: 4px; margin-bottom: 15px; font-weight: bold; border-left: 5px solid #2e7d32; }
        .alert-error { background: #ffebee; color: #c62828; padding: 15px; border-radius: 4px; margin-bottom: 15px; font-weight: bold; border-left: 5px solid #c62828; }

        /* Media Queries - Responsividade para Formulário e Layout */
        @media (max-width: 1024px) {
            .form-grid { grid-template-columns: repeat(2, 1fr); }
        }

        @media (max-width: 768px) {
            .page-header { flex-direction: column; align-items: stretch; }
            .form-grid { grid-template-columns: 1fr; }
            .form-group.span-2 { grid-column: 1 / -1; }
            .action-buttons { flex-direction: column; }
            .btn-action-auto { width: 100%; }
        }
    </style>
</head>
<body>

    <header class="top-bar">
        <button id="menu-toggle" class="menu-toggle">☰</button>
        <div class="landing-brand" style="font-size: 1.2rem; margin-left: 10px; color: var(--cpxb-white) !important;">
            CPXB <span style="color: var(--cpxb-white) !important;">ERP</span>
        </div>
        <div class="user-info">
            <span><?php echo htmlspecialchars($sessao_user_nome); ?> | <?php echo htmlspecialchars($sessao_empresa_nome); ?></span>
        </div>
    </header>

    <div class="main-container">
        <!-- Inclusão do Menu Centralizado -->
        <?php include '../includes/sidebar.php'; ?>

        <main class="content">
            <?php echo $msg_feedback; ?>

            <div class="page-header">
                <h2>Gestão de Serviços (NFSe)</h2>
                <button class="btn-action btn-action-auto" onclick="novoServico()">+ Novo Serviço</button>
            </div>

            <div class="form-panel" id="formPanel">
                <form action="servicos.php" method="POST" id="formServico">
                    <input type="hidden" name="acao" value="salvar">
                    <input type="hidden" name="id" id="servico_id" value="">

                    <div class="form-grid">
                        <div class="section-title">Dados do Serviço</div>
                        <div class="form-group">
                            <label>Código Interno</label>
                            <input type="text" name="codigo_interno" id="codigo_interno" class="form-control uppercase" maxlength="50" placeholder="Ex: SRV01" oninput="forcarMaiuscula(this)">
                        </div>
                        <div class="form-group span-2">
                            <label>Descrição do Serviço *</label>
                            <input type="text" name="descricao" id="descricao" class="form-control uppercase" required maxlength="255" oninput="forcarMaiuscula(this)">
                        </div>
                        <div class="form-group">
                            <label>Valor Base (R$) *</label>
                            <input type="number" step="0.01" name="valor" id="valor" class="form-control" required placeholder="0.00">
                        </div>

                        <div class="section-title">Parâmetros Fiscais (Prefeitura)</div>
                        <div class="form-group span-2">
                            <label>Código LC 116/03 *</label>
                            <input type="text" name="codigo_lc116" id="codigo_lc116" class="form-control" required maxlength="5" placeholder="Ex: 14.01" oninput="mascaraLC116(this)">
                        </div>
                        <div class="form-group span-2">
                            <label>CNAE Relacionado *</label>
                            <input type="text" name="cnae" id="cnae" class="form-control" required maxlength="7" placeholder="Apenas números" oninput="this.value = this.value.replace(/[^0-9]/g, '')">
                        </div>
                        <div class="form-group">
                            <label>Alíquota ISS (%) *</label>
                            <input type="number" step="0.01" name="aliquota_iss" id="aliquota_iss" class="form-control" required value="0.00">
                        </div>
                        <div class="form-group">
                            <label>Retenção de ISS</label>
                            <select name="retem_iss" id="retem_iss" class="form-control">
                                <option value="0">Não Reter</option>
                                <option value="1">Reter na Fonte</option>
                            </select>
                        </div>

                        <div class="action-buttons">
                            <button type="submit" class="btn-action">Salvar Serviço</button>
                            <button type="button" class="btn-action" style="background: #999;" onclick="fecharForm()">Cancelar</button>
                        </div>
                    </div>
                </form>
            </div>

            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Cód. Interno</th>
                            <th>Descrição</th>
                            <th style="text-align: right;">Valor (R$)</th>
                            <th>Cód. LC 116</th>
                            <th style="width: 140px; text-align: center;">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($servicos) > 0): ?>
                            <?php foreach ($servicos as $s): ?>
                                <tr>
                                    <td style="font-family: monospace; font-size: 1.05rem;"><?php echo htmlspecialchars($s['codigo_interno'] ?: '-'); ?></td>
                                    <td><strong><?php echo htmlspecialchars($s['descricao']); ?></strong></td>
                                    <td style="color: #2e7d32; font-weight: bold; text-align: right;">R$ <?php echo number_format($s['valor'], 2, ',', '.'); ?></td>
                                    <td><?php echo htmlspecialchars($s['codigo_lc116']); ?></td>
                                    <td style="text-align: center;">
                                        <button type="button" class="btn-edit" onclick='editarServico(<?php echo json_encode($s, JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>Editar</button>
                                        <form action="servicos.php" method="POST" style="display:inline;" onsubmit="return confirm('ATENÇÃO:\nDeseja inativar este serviço? Ele não aparecerá mais nas notas fiscais.');">
                                            <input type="hidden" name="acao" value="excluir">
                                            <input type="hidden" name="id_excluir" value="<?php echo $s['id']; ?>">
                                            <button type="submit" class="btn-danger">Inativar</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="5" style="text-align: center; color: var(--text-muted); padding: 30px;">Nenhum serviço cadastrado no catálogo.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

        </main>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        const panel = document.getElementById('formPanel');
        const form = document.getElementById('formServico');

        // ==========================================
        // FORÇAR CAIXA ALTA (Em tempo real)
        // ==========================================
        function forcarMaiuscula(input) {
            let start = input.selectionStart;
            let end = input.selectionEnd;
            input.value = input.value.toUpperCase();
            input.setSelectionRange(start, end);
        }

        // ==========================================
        // MÁSCARA PARA CÓDIGO DE SERVIÇO LC 116/03
        // ==========================================
        function mascaraLC116(i) {
            let v = i.value.replace(/\D/g,""); // Remove tudo que não for dígito
            if (v.length > 2) {
                v = v.replace(/^(\d{2})(\d)/, "$1.$2");
            }
            i.value = v;
        }

        // ==========================================
        // CONTROLE DO FORMULÁRIO
        // ==========================================
        function novoServico() {
            form.reset();
            document.getElementById('servico_id').value = '';
            panel.style.display = 'block';
            document.getElementById('codigo_interno').focus();
        }

        function editarServico(s) {
            document.getElementById('servico_id').value = s.id;
            const campos = ['codigo_interno', 'descricao', 'valor', 'codigo_lc116', 'cnae', 'aliquota_iss', 'retem_iss'];
            campos.forEach(campo => {
                let el = document.getElementById(campo);
                if (el) el.value = s[campo] !== null ? s[campo] : '';
            });
            panel.style.display = 'block';
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function fecharForm() {
            panel.style.display = 'none';
        }
    </script>
</body>
</html>