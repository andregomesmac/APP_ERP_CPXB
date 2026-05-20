<?php
// Arquivo: /cadastro/produtos.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$db = new Database();
$conn = $db->getConnection();
$msg_feedback = '';
$erro_listagem = '';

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
        
        $codigo_barras = trim($_POST['codigo_barras']);
        $descricao = mb_strtoupper(trim($_POST['descricao']), 'UTF-8');
        $unidade_medida = mb_strtoupper(trim($_POST['unidade_medida']), 'UTF-8');
        
        $preco_venda = sanitizarFloat($_POST['preco_venda']);
        $estoque_atual = sanitizarFloat($_POST['estoque_atual']);
        
        $ncm = preg_replace('/[^0-9]/', '', $_POST['ncm']);
        $cest = preg_replace('/[^0-9]/', '', $_POST['cest']);
        $cfop_padrao = preg_replace('/[^0-9]/', '', $_POST['cfop_padrao']);
        $origem = (int)$_POST['origem'];
        $cst_csosn = trim($_POST['cst_csosn']);
        
        $aliquota_icms = sanitizarFloat($_POST['aliquota_icms']);
        $aliquota_pis = sanitizarFloat($_POST['aliquota_pis']);
        $aliquota_cofins = sanitizarFloat($_POST['aliquota_cofins']);

        try {
            if ($id) {
                // UPDATE
                $sql = "UPDATE produtos SET codigo_barras=?, descricao=?, unidade_medida=?, preco_venda=?, estoque_atual=?, ncm=?, cest=?, cfop_padrao=?, origem=?, cst_csosn=?, aliquota_icms=?, aliquota_pis=?, aliquota_cofins=? WHERE id=? AND empresa_id=?";
                $stmt = $conn->prepare($sql);
                $stmt->execute([$codigo_barras, $descricao, $unidade_medida, $preco_venda, $estoque_atual, $ncm, $cest, $cfop_padrao, $origem, $cst_csosn, $aliquota_icms, $aliquota_pis, $aliquota_cofins, $id, $sessao_empresa_id]);
                $msg_feedback = "<div class='alert-success'>Produto atualizado com sucesso.</div>";
            } else {
                // INSERT
                $sql = "INSERT INTO produtos (empresa_id, codigo_barras, descricao, unidade_medida, preco_venda, estoque_atual, ncm, cest, cfop_padrao, origem, cst_csosn, aliquota_icms, aliquota_pis, aliquota_cofins) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                $stmt = $conn->prepare($sql);
                $stmt->execute([$sessao_empresa_id, $codigo_barras, $descricao, $unidade_medida, $preco_venda, $estoque_atual, $ncm, $cest, $cfop_padrao, $origem, $cst_csosn, $aliquota_icms, $aliquota_pis, $aliquota_cofins]);
                $msg_feedback = "<div class='alert-success'>Produto cadastrado com sucesso.</div>";
            }
        } catch (PDOException $e) {
            error_log("Erro ao salvar produto: " . $e->getMessage());
            $msg_feedback = "<div class='alert-error'>Erro Crítico SQL: " . $e->getMessage() . "</div>";
        }
    } elseif ($acao === 'excluir') {
        $id_excluir = (int)$_POST['id_excluir'];
        try {
            // DELETE FÍSICO
            $stmt = $conn->prepare("DELETE FROM produtos WHERE id=? AND empresa_id=?");
            $stmt->execute([$id_excluir, $sessao_empresa_id]);
            $msg_feedback = "<div class='alert-success'>Produto excluído definitivamente do banco de dados.</div>";
        } catch (PDOException $e) {
            $msg_feedback = "<div class='alert-error'>Erro ao excluir: O produto já pode estar vinculado a uma nota fiscal ou venda.</div>";
        }
    }
}

// ==========================================
// FILTROS DE BUSCA (GET)
// ==========================================
$filtro_codigo    = trim($_GET['busca_codigo'] ?? '');
$filtro_descricao = trim($_GET['busca_descricao'] ?? '');
$filtro_preco     = trim($_GET['busca_preco'] ?? '');

$sql_lista = "SELECT * FROM produtos WHERE empresa_id = ?";
$params_lista = [$sessao_empresa_id];

if ($filtro_codigo !== '') {
    $sql_lista .= " AND codigo_barras LIKE ?";
    $params_lista[] = "%{$filtro_codigo}%";
}

if ($filtro_descricao !== '') {
    $sql_lista .= " AND descricao LIKE ?";
    $params_lista[] = "%{$filtro_descricao}%";
}

if ($filtro_preco !== '') {
    $preco_sanitizado = sanitizarFloat($filtro_preco);
    $sql_lista .= " AND preco_venda = ?";
    $params_lista[] = $preco_sanitizado;
}

$sql_lista .= " ORDER BY descricao ASC";

// Busca a lista de produtos blindada
$produtos = [];
try {
    $stmt_lista = $conn->prepare($sql_lista);
    $stmt_lista->execute($params_lista);
    $produtos = $stmt_lista->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $erro_listagem = $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cadastro de Produtos | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/logo.png" type="image/png">
    <script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>
    <style>
        * { box-sizing: border-box; }
        
        /* HEADER PADRÃO GLOBAL INJETADO */
        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }
        
        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 2px solid var(--border-color); padding-bottom: 10px; flex-wrap: wrap; gap: 15px; }
        .page-header h2 { color: var(--cpxb-blue); margin: 0; }
        
        .btn-action { background: var(--cpxb-blue); color: #fff; padding: 10px 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; width: 100%; text-align: center; }
        .btn-action:hover { background: var(--cpxb-black); }
        .btn-action-auto { width: auto; }
        
        .btn-clear { background: #cfd8dc; color: #455a64; padding: 10px 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; text-decoration: none; display: inline-block; text-align: center; transition: 0.3s; }
        .btn-clear:hover { background: #b0bec5; }
        
        .btn-danger { background: var(--cpxb-pink); color: #fff; padding: 6px 12px; border: none; border-radius: 4px; cursor: pointer; font-size: 0.85rem; font-weight: bold; }
        .btn-edit { background: #2e7d32; color: #fff; padding: 6px 12px; border: none; border-radius: 4px; cursor: pointer; font-size: 0.85rem; margin-right: 5px; font-weight: bold; }
        
        /* FILTROS E BUSCA */
        .filter-panel { background: #fdfdfd; padding: 20px; border-radius: 8px; border: 1px solid #eceff1; margin-bottom: 20px; }
        .filter-grid { display: grid; grid-template-columns: 1fr 2fr 1fr auto auto; gap: 10px; align-items: end; }
        .filter-group { display: flex; flex-direction: column; }
        .filter-group label { font-size: 0.85rem; font-weight: bold; color: #666; margin-bottom: 5px; }

        /* TABELA COM SCROLL VERTICAL LIMITADO */
        .table-responsive { 
            width: 100%; 
            max-height: calc(100vh - 100px); /* Ajusta a altura com base no tamanho da tela */
            overflow-y: auto; 
            overflow-x: auto; 
            background: #fff; 
            border-radius: 8px; 
            box-shadow: 0 4px 10px rgba(0,0,0,0.05); 
        }
        .data-table { width: 100%; min-width: 800px; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 12px 15px; border-bottom: 1px solid var(--border-color); text-align: left; }
        
        /* Cabeçalho Sticky para acompanhar o Scroll */
        .data-table th { 
            position: sticky; 
            top: 0; 
            z-index: 10; 
            background: var(--cpxb-black); 
            color: var(--cpxb-white); 
            font-size: 0.9rem; 
            text-transform: uppercase; 
            box-shadow: 0 2px 5px rgba(0,0,0,0.1);
        }
        .data-table tr:hover td { background: #f9f9f9; }
        
        .form-panel { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); margin-bottom: 20px; display: none; border-top: 4px solid var(--cpxb-blue); }
        .form-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; }
        .form-group { display: flex; flex-direction: column; }
        .form-group.span-2 { grid-column: span 2; }
        .form-group label { font-weight: bold; margin-bottom: 5px; font-size: 0.9rem; color: #333; }
        .form-control { padding: 10px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 1rem; width: 100%; }
        .form-control:focus { border-color: var(--cpxb-blue); outline: none; }
        .uppercase { text-transform: uppercase; }
        
        .section-title { grid-column: 1 / -1; font-size: 1.1rem; color: var(--cpxb-blue); margin-top: 15px; border-bottom: 1px solid #eee; padding-bottom: 5px; font-weight: bold; }
        .action-buttons { grid-column: 1 / -1; display: flex; gap: 10px; margin-top: 15px; border-top: 1px solid #eee; padding-top: 15px; }

        .alert-success { background: #e8f5e9; color: #2e7d32; padding: 15px; border-radius: 4px; margin-bottom: 15px; font-weight: bold; border-left: 5px solid #2e7d32; }
        .alert-error { background: #ffebee; color: #c62828; padding: 15px; border-radius: 4px; margin-bottom: 15px; font-weight: bold; border-left: 5px solid #c62828; }
        .alert-critical { background: #ffebee; border-left: 5px solid #c62828; padding: 20px; border-radius: 4px; color: #c62828; font-weight: bold; margin-bottom: 30px; font-family: monospace; }

        /* Botão Câmera UI */
        .btn-camera-small { background: #37474f; color: #fff; border: none; padding: 6px 12px; border-radius: 4px; font-size: 0.8rem; font-weight: bold; cursor: pointer; margin-top: 5px; width: fit-content; transition: 0.2s; }
        .btn-camera-small:hover { background: #455a64; }

        /* Modal do Leitor de Câmera */
        #camera-modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.9); z-index: 10000; justify-content: center; align-items: center; flex-direction: column; }
        #reader { width: 100%; max-width: 500px; background: #000; border: 2px solid var(--cpxb-pink, #d81b60); border-radius: 8px; overflow: hidden; }
        .btn-close-camera { background: #ff5252; color: #fff; border: none; padding: 15px 30px; border-radius: 30px; font-weight: 900; margin-top: 20px; cursor: pointer; font-size: 1.1rem; text-transform: uppercase; }

        /* Media Queries - Responsividade Bruta */
        @media (max-width: 1024px) {
            .form-grid { grid-template-columns: repeat(2, 1fr); }
            .filter-grid { grid-template-columns: 1fr 1fr; }
            .filter-group[style] { grid-column: span 1 !important; }
        }

        @media (max-width: 768px) {
            .page-header { flex-direction: column; align-items: stretch; }
            .form-grid { grid-template-columns: 1fr; }
            .form-group.span-2 { grid-column: 1 / -1; }
            .action-buttons { flex-direction: column; }
            .btn-action-auto { width: 100%; }
            .filter-grid { grid-template-columns: 1fr; }
            .filter-group[style] { grid-column: 1 / -1 !important; }
            /* Ajusta a altura da tabela para mobile */
            .table-responsive { max-height: 60vh; }
        }
        
        @media (max-width: 480px) {
            .top-bar { padding: 10px; }
            .brand-text { font-size: 1.2rem; }
            .header-logo-dash { width: 30px; height: 30px; }
            .page-header h2 { font-size: 1.4rem; }
            .form-panel { padding: 15px; }
        }
    </style>
</head>
<body>

    <div id="camera-modal">
        <div id="reader"></div>
        <button class="btn-close-camera" onclick="pararCamera()">Cancelar / Fechar Câmera</button>
    </div>

    <header class="top-bar">
        <div class="top-bar-custom">
            <button id="menu-toggle" class="menu-toggle">☰</button>
            <div class="brand-container">
                <img src="<?php echo BASE_URL; ?>/assets/logo.png" alt="CPXB" class="header-logo-dash" onerror="this.style.display='none'">
                <div class="brand-text">CPXB <span>ERP</span></div>
            </div>
        </div>
    </header>

    <div class="main-container">
        <?php include '../includes/sidebar.php'; ?>

        <main class="content">
            <?php echo $msg_feedback; ?>

            <?php if (!empty($erro_listagem)): ?>
                <div class="alert-critical">
                    ⚠ ALERTA DE SISTEMA: Ocorreu um erro de SQL na listagem de produtos.<br>
                    <span style="font-size: 0.9rem; color: #333; display: block; margin-top: 10px;"><?php echo htmlspecialchars($erro_listagem); ?></span>
                </div>
            <?php endif; ?>

            <div class="page-header">
                <h2>Gestão de Produtos (Estoque / Fiscal)</h2>
                <button class="btn-action btn-action-auto" onclick="novoProduto()">+ Novo Produto</button>
            </div>

            <div class="filter-panel">
                <form action="produtos.php" method="GET" class="filter-grid">
                    <div class="filter-group">
                        <label>Código de Barras</label>
                        <input type="text" name="busca_codigo" class="form-control" value="<?php echo htmlspecialchars($filtro_codigo); ?>" placeholder="Ex: 789...">
                    </div>
                    <div class="filter-group" style="grid-column: span 2;">
                        <label>Descrição</label>
                        <input type="text" name="busca_descricao" class="form-control uppercase" value="<?php echo htmlspecialchars($filtro_descricao); ?>" placeholder="Buscar por nome do produto...">
                    </div>
                    <div class="filter-group">
                        <label>Preço Exato (R$)</label>
                        <input type="number" step="0.01" name="busca_preco" class="form-control" value="<?php echo htmlspecialchars($filtro_preco); ?>" placeholder="0.00">
                    </div>
                    <div class="filter-group">
                        <button type="submit" class="btn-action">Filtrar</button>
                    </div>
                    <div class="filter-group">
                        <a href="produtos.php" class="btn-clear">Limpar</a>
                    </div>
                </form>
            </div>

            <div class="form-panel" id="formPanel">
                <form action="produtos.php" method="POST" id="formProduto">
                    <input type="hidden" name="acao" value="salvar">
                    <input type="hidden" name="id" id="produto_id" value="">

                    <div class="form-grid">
                        <div class="section-title">Dados Gerais e Estoque</div>
                        <div class="form-group span-2">
                            <label>Descrição *</label>
                            <input type="text" name="descricao" id="descricao" class="form-control uppercase" required maxlength="150" oninput="forcarMaiuscula(this)">
                        </div>
                        <div class="form-group">
                            <label>Código de Barras (EAN/GTIN)</label>
                            <input type="text" name="codigo_barras" id="codigo_barras" class="form-control" maxlength="50" placeholder="Sem pontos ou traços">
                            <button type="button" class="btn-camera-small" onclick="iniciarCamera()">📷 Ler c/ Câmera</button>
                        </div>
                        <div class="form-group">
                            <label>Unidade (Ex: UN, KG, PC) *</label>
                            <input type="text" name="unidade_medida" id="unidade_medida" class="form-control uppercase" required maxlength="10" oninput="forcarMaiuscula(this)">
                        </div>
                        <div class="form-group">
                            <label>Preço de Venda Final (R$) *</label>
                            <input type="number" step="0.01" name="preco_venda" id="preco_venda" class="form-control" required placeholder="0.00">
                        </div>
                        <div class="form-group">
                            <label>Saldo de Estoque Atual</label>
                            <input type="number" step="0.001" name="estoque_atual" id="estoque_atual" class="form-control" value="0.000" required>
                        </div>

                        <div class="section-title">Parâmetros Fiscais (Obrigatório para Emissão Sefaz)</div>
                        <div class="form-group">
                            <label>NCM (8 Dígitos) *</label>
                            <input type="text" name="ncm" id="ncm" class="form-control" required maxlength="10" placeholder="Ex: 87089990">
                        </div>
                        <div class="form-group">
                            <label>CEST</label>
                            <input type="text" name="cest" id="cest" class="form-control" maxlength="10">
                        </div>
                        <div class="form-group">
                            <label>CFOP Padrão de Venda *</label>
                            <input type="text" name="cfop_padrao" id="cfop_padrao" class="form-control" required maxlength="4" placeholder="Ex: 5102">
                        </div>
                        <div class="form-group">
                            <label>Origem da Mercadoria *</label>
                            <select name="origem" id="origem" class="form-control" required>
                                <option value="0">0 - Nacional</option>
                                <option value="1">1 - Estrangeira (Importação Direta)</option>
                                <option value="2">2 - Estrangeira (Adquirida no Mercado Interno)</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>CSOSN / CST (Simples Nacional) *</label>
                            <input type="text" name="cst_csosn" id="cst_csosn" class="form-control" required maxlength="4" placeholder="Ex: 102 ou 500">
                        </div>
                        
                        <div class="section-title" style="border:none; margin-bottom: -10px;">Alíquotas Internas (Apenas se aplicável)</div>
                        <div class="form-group">
                            <label>ICMS (%)</label>
                            <input type="number" step="0.01" name="aliquota_icms" id="aliquota_icms" class="form-control" value="0.00">
                        </div>
                        <div class="form-group">
                            <label>PIS (%)</label>
                            <input type="number" step="0.01" name="aliquota_pis" id="aliquota_pis" class="form-control" value="0.00">
                        </div>
                        <div class="form-group">
                            <label>COFINS (%)</label>
                            <input type="number" step="0.01" name="aliquota_cofins" id="aliquota_cofins" class="form-control" value="0.00">
                        </div>

                        <div class="action-buttons">
                            <button type="submit" class="btn-action">Salvar Registro</button>
                            <button type="button" class="btn-action" style="background: #999;" onclick="fecharForm()">Cancelar</button>
                        </div>
                    </div>
                </form>
            </div>

            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Cód. Barras</th>
                            <th>Descrição do Produto</th>
                            <th style="text-align: right;">Preço (R$)</th>
                            <th style="text-align: right;">Estoque (UN)</th>
                            <th style="width: 180px; text-align: center;">Operações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($produtos) > 0): ?>
                            <?php foreach ($produtos as $p): ?>
                                <tr>
                                    <td style="font-family: monospace; font-size: 0.95rem;"><?php echo htmlspecialchars($p['codigo_barras'] ?: '-'); ?></td>
                                    <td><strong><?php echo htmlspecialchars($p['descricao']); ?></strong></td>
                                    <td style="color: #2e7d32; font-weight: bold; text-align: right;">R$ <?php echo number_format($p['preco_venda'], 2, ',', '.'); ?></td>
                                    <td style="text-align: right;">
                                        <?php 
                                            $cor_estoque = ($p['estoque_atual'] <= 5) ? '#c62828' : '#333';
                                        ?>
                                        <span style="font-weight: bold; color: <?php echo $cor_estoque; ?>;">
                                            <?php echo number_format($p['estoque_atual'], 3, ',', '.'); ?>
                                        </span> 
                                        <span style="font-size: 0.8rem; color:#666;"><?php echo htmlspecialchars($p['unidade_medida']); ?></span>
                                    </td>
                                    <td style="text-align: center;">
                                        <button type="button" class="btn-edit" onclick='editarProduto(<?php echo json_encode($p, JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>Editar</button>
                                        
                                        <form action="produtos.php" method="POST" style="display:inline;" onsubmit="return confirm('ATENÇÃO:\nDeseja excluir FÍSICA e DEFINITIVAMENTE este produto do banco?');">
                                            <input type="hidden" name="acao" value="excluir">
                                            <input type="hidden" name="id_excluir" value="<?php echo $p['id']; ?>">
                                            <button type="submit" class="btn-danger">Excluir</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="5" style="text-align: center; color: var(--text-muted); padding: 30px;">Nenhum produto localizado com os filtros informados.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

        </main>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        const panel = document.getElementById('formPanel');
        const form = document.getElementById('formProduto');
        let html5QrCode = null;

        // ==========================================
        // MOTOR DE CÂMERA E LEITURA DE CÓDIGO
        // ==========================================
        function iniciarCamera() {
            document.getElementById('camera-modal').style.display = 'flex';
            
            if (!html5QrCode) {
                html5QrCode = new Html5Qrcode("reader");
            }
            
            const config = { fps: 10, qrbox: { width: 250, height: 150 } };
            
            // Força o uso da câmera traseira (environment)
            html5QrCode.start({ facingMode: "environment" }, config, 
                (decodedText, decodedResult) => {
                    // SUCESSO NA LEITURA
                    pararCamera();
                    const inputCodigo = document.getElementById('codigo_barras');
                    inputCodigo.value = decodedText;
                    
                    // Dispara evento nativo para limpar qualquer validação e dar feedback
                    inputCodigo.dispatchEvent(new Event('input'));
                    inputCodigo.focus();
                },
                (errorMessage) => {
                    // Ignora erros de parse contínuo do frame
                }
            ).catch(err => {
                alert("Erro ao acessar a câmera. Verifique as permissões do navegador e se o site possui HTTPS ativo.");
                pararCamera();
            });
        }

        function pararCamera() {
            if (html5QrCode && html5QrCode.isScanning) {
                html5QrCode.stop().then(() => {
                    document.getElementById('camera-modal').style.display = 'none';
                }).catch(err => {
                    console.error("Erro ao parar a câmera", err);
                    document.getElementById('camera-modal').style.display = 'none';
                });
            } else {
                document.getElementById('camera-modal').style.display = 'none';
            }
        }

        // ==========================================
        // MANIPULAÇÃO DO FORMULÁRIO DE PRODUTOS
        // ==========================================
        function forcarMaiuscula(input) {
            if (document.activeElement === input && typeof input.selectionStart === 'number') {
                let start = input.selectionStart;
                let end = input.selectionEnd;
                input.value = input.value.toUpperCase();
                input.setSelectionRange(start, end);
            } else {
                input.value = input.value.toUpperCase();
            }
        }

        function novoProduto() {
            form.reset();
            document.getElementById('produto_id').value = '';
            panel.style.display = 'block';
            document.getElementById('descricao').focus();
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function editarProduto(p) {
            document.getElementById('produto_id').value = p.id;
            document.getElementById('descricao').value = p.descricao;
            document.getElementById('codigo_barras').value = p.codigo_barras;
            document.getElementById('unidade_medida').value = p.unidade_medida;
            document.getElementById('preco_venda').value = p.preco_venda;
            document.getElementById('estoque_atual').value = p.estoque_atual;
            document.getElementById('ncm').value = p.ncm;
            document.getElementById('cest').value = p.cest;
            document.getElementById('cfop_padrao').value = p.cfop_padrao;
            document.getElementById('origem').value = p.origem;
            document.getElementById('cst_csosn').value = p.cst_csosn;
            document.getElementById('aliquota_icms').value = p.aliquota_icms;
            document.getElementById('aliquota_pis').value = p.aliquota_pis;
            document.getElementById('aliquota_cofins').value = p.aliquota_cofins;
            
            panel.style.display = 'block';
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function fecharForm() {
            panel.style.display = 'none';
        }
    </script>
</body>
</html>