<?php
// Arquivo: /admin/pedidos.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$db = new Database();
$conn = $db->getConnection();

// ==========================================
// API REST INTERNA (SALVAR PEDIDO)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    $data = json_decode(file_get_contents('php://input'), true);
    $acao = $data['acao'] ?? '';

    if ($acao === 'salvar_pedido') {
        $cliente_id = (int)$data['cliente_id'];
        $veiculo_id = !empty($data['veiculo_id']) ? (int)$data['veiculo_id'] : null;
        $status = $data['status'];
        $tipo_frete = (int)$data['tipo_frete'];
        
        $valor_frete = (float)$data['valor_frete'];
        $valor_desconto = (float)$data['valor_desconto'];
        $peso_bruto = (float)$data['peso_bruto'];
        $peso_liquido = (float)$data['peso_liquido'];
        $volumes = (int)$data['volumes'];
        $observacoes = mb_strtoupper(trim($data['observacoes']), 'UTF-8');
        $itens = $data['itens'] ?? [];

        if (empty($cliente_id) || empty($itens)) {
            header('Content-Type: application/json');
            exit(json_encode(['status' => 'error', 'message' => 'Cliente e itens do pedido são obrigatórios.']));
        }

        try {
            $conn->beginTransaction();

            $valor_produtos = 0;
            foreach ($itens as $item) {
                $valor_produtos += ((float)$item['preco'] * (float)$item['quantidade']);
            }
            $valor_total = ($valor_produtos + $valor_frete) - $valor_desconto;

            $stmt_num = $conn->prepare("SELECT COALESCE(MAX(numero_pedido), 0) + 1 FROM pedidos_venda WHERE empresa_id = ?");
            $stmt_num->execute([$sessao_empresa_id]);
            $numero_pedido = $stmt_num->fetchColumn();

            $sql_pedido = "INSERT INTO pedidos_venda (empresa_id, usuario_id, cliente_id, veiculo_id, numero_pedido, status, valor_produtos, valor_frete, valor_desconto, valor_total, tipo_frete, peso_bruto, peso_liquido, volumes, observacoes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt_pedido = $conn->prepare($sql_pedido);
            $stmt_pedido->execute([$sessao_empresa_id, $sessao_user_id, $cliente_id, $veiculo_id, $numero_pedido, $status, $valor_produtos, $valor_frete, $valor_desconto, $valor_total, $tipo_frete, $peso_bruto, $peso_liquido, $volumes, $observacoes]);
            $pedido_id = $conn->lastInsertId();

            $sql_item = "INSERT INTO pedidos_venda_itens (pedido_id, produto_id, quantidade, valor_unitario, valor_total) VALUES (?, ?, ?, ?, ?)";
            $stmt_item = $conn->prepare($sql_item);

            $sql_estoque = "UPDATE produtos SET estoque_atual = estoque_atual - ? WHERE id = ? AND empresa_id = ?";
            $stmt_estoque = $conn->prepare($sql_estoque);

            foreach ($itens as $item) {
                $qte = (float)$item['quantidade'];
                $preco = (float)$item['preco'];
                $subtotal = $qte * $preco;

                $stmt_item->execute([$pedido_id, $item['id'], $qte, $preco, $subtotal]);
                
                if ($status === 'aprovado') {
                    $stmt_estoque->execute([$qte, $item['id'], $sessao_empresa_id]);
                }
            }

            $conn->commit();
            header('Content-Type: application/json');
            exit(json_encode(['status' => 'success', 'pedido_id' => $pedido_id, 'numero_pedido' => $numero_pedido]));

        } catch (Exception $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            error_log("Erro Crítico Pedido Atacado: " . $e->getMessage());
            header('Content-Type: application/json');
            exit(json_encode(['status' => 'error', 'message' => 'Erro interno ao salvar pedido no banco de dados.']));
        }
    }
}

// ==========================================
// PRÉ-CARREGAMENTO DE DADOS (DOM)
// ==========================================
$clientes = $conn->prepare("SELECT id, cpf_cnpj, nome_razao_social FROM clientes WHERE empresa_id = ? ORDER BY nome_razao_social ASC");
$clientes->execute([$sessao_empresa_id]);

$veiculos = $conn->prepare("SELECT id, placa, tipo_veiculo FROM veiculos WHERE empresa_id = ? AND status = 'ativo' ORDER BY placa ASC");
$veiculos->execute([$sessao_empresa_id]);

$produtos = $conn->prepare("SELECT id, codigo_barras, descricao, preco_venda, estoque_atual, unidade_medida FROM produtos WHERE empresa_id = ? ORDER BY descricao ASC");
$produtos->execute([$sessao_empresa_id]);
$produtos_json = json_encode($produtos->fetchAll(PDO::FETCH_ASSOC));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pedido Atacado (B2B) | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>
    <style>
        * { box-sizing: border-box; }
        
        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }

        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 2px solid var(--border-color); padding-bottom: 10px; flex-wrap: wrap; gap: 15px; }
        .page-header h2 { color: var(--cpxb-blue); margin: 0; font-size: 1.6rem; }
        
        .form-panel { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); margin-bottom: 30px; border-top: 5px solid var(--cpxb-blue); }
        .form-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; }
        .form-group { display: flex; flex-direction: column; position: relative; }
        .form-group.span-2 { grid-column: span 2; }
        .form-group.span-4 { grid-column: span 4; }
        .form-group label { font-weight: bold; margin-bottom: 5px; font-size: 0.9rem; color: #333; }
        
        .form-control { padding: 10px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 1rem; width: 100%; transition: 0.3s; }
        .form-control:focus { border-color: var(--cpxb-blue); outline: none; box-shadow: 0 0 5px rgba(21, 101, 192, 0.2); }
        
        .section-title { grid-column: 1 / -1; font-size: 1.1rem; color: var(--cpxb-blue); margin-top: 15px; border-bottom: 1px solid #eee; padding-bottom: 5px; font-weight: bold; }

        /* Estilos Isolados para o Módulo de Pedidos */
        .grid-detail { 
            display: grid; 
            grid-template-columns: 3fr 1fr 1fr 1fr auto; 
            gap: 15px; 
            align-items: end; 
            background: #fff; 
            padding: 20px; 
            border-radius: 8px; 
            margin-bottom: 20px; 
            border: 1px solid var(--border-color); 
            box-shadow: 0 2px 5px rgba(0,0,0,0.02);
            position: relative;
        }
        
        .busca-wrapper { display: flex; gap: 10px; width: 100%; }
        .btn-camera-small { background: #37474f; color: #fff; border: none; border-radius: 4px; width: 42px; height: 42px; display: flex; align-items: center; justify-content: center; cursor: pointer; transition: 0.2s; font-size: 1.2rem; }
        .btn-camera-small:hover { background: #1565c0; }

        /* Modal do Leitor de Câmera */
        #camera-modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.9); z-index: 10000; justify-content: center; align-items: center; flex-direction: column; }
        #reader { width: 100%; max-width: 500px; background: #000; border: 2px solid var(--cpxb-pink, #d81b60); border-radius: 8px; overflow: hidden; }
        .btn-close-camera { background: #ff5252; color: #fff; border: none; padding: 15px 30px; border-radius: 30px; font-weight: 900; margin-top: 20px; cursor: pointer; font-size: 1.1rem; text-transform: uppercase; }
        
        /* AutoComplete Styles */
        .autocomplete-container { position: relative; width: 100%; }
        .autocomplete-results {
            position: absolute; top: 100%; left: 0; width: 100%; background: #fff;
            border: 1px solid var(--border-color); border-radius: 4px; box-shadow: 0 4px 10px rgba(0,0,0,0.1);
            z-index: 100; max-height: 200px; overflow-y: auto; display: none;
        }
        .autocomplete-item { padding: 10px; border-bottom: 1px solid #f0f0f0; cursor: pointer; font-size: 0.9rem; }
        .autocomplete-item:hover, .autocomplete-item.active { background: #f5f5f5; color: var(--cpxb-blue); font-weight: bold; }
        .autocomplete-item strong { display: block; color: var(--cpxb-black); }
        .autocomplete-item span { font-size: 0.8rem; color: #777; }

        .table-responsive { width: 100%; overflow-x: auto; background: #fff; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.05); margin-bottom: 20px; }
        .data-table { width: 100%; min-width: 800px; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 12px 15px; border-bottom: 1px solid var(--border-color); text-align: left; }
        .data-table th { background: var(--cpxb-black); color: var(--cpxb-white); font-size: 0.9rem; text-transform: uppercase; }

        .totais-panel { 
            background: #e3f2fd; 
            padding: 25px; 
            border-radius: 8px; 
            border: 1px solid #bbdefb; 
            display: grid; 
            grid-template-columns: repeat(4, 1fr); 
            gap: 20px; 
            align-items: center; 
        }
        
        .total-box { display: flex; flex-direction: column; }
        .total-box label { color: #1565c0; font-weight: bold; font-size: 0.85rem; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 5px; }
        .total-box span { font-size: 1.6rem; font-weight: bold; color: var(--cpxb-black); }
        .total-box.highlight span { color: #2e7d32; font-size: 2.2rem; }
        
        .btn-add { background: var(--cpxb-pink); color: #fff; padding: 12px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; height: 43px; display: flex; align-items: center; justify-content: center; transition: 0.3s; width: 100%; white-space: nowrap;}
        .btn-add:hover { background: var(--cpxb-black); }
        
        .btn-remove { background: #ffebee; color: #c62828; border: none; padding: 8px 12px; border-radius: 4px; cursor: pointer; font-weight: bold; transition: 0.3s; }
        .btn-remove:hover { background: #c62828; color: #fff; }

        .btn-finalizar-pedido { background: var(--cpxb-blue); color: #fff; padding: 20px 40px; border: none; border-radius: 6px; cursor: pointer; font-weight: 900; font-size: 1.3rem; transition: 0.3s; text-transform: uppercase; width: 100%; margin-top: 20px; box-shadow: 0 5px 15px rgba(21, 101, 192, 0.3); }
        .btn-finalizar-pedido:hover { background: var(--cpxb-black); transform: translateY(-2px); }
        .btn-finalizar-pedido:disabled { background: #999; cursor: not-allowed; transform: none; box-shadow: none; }

        @media (max-width: 1024px) {
            .form-grid { grid-template-columns: repeat(2, 1fr); }
            .grid-detail { grid-template-columns: 2fr 1fr 1fr; }
            .grid-detail .form-group:last-child { grid-column: span 3; }
        }

        @media (max-width: 768px) {
            .form-grid { grid-template-columns: 1fr; }
            .form-group.span-2, .form-group.span-4 { grid-column: 1 / -1; }
            .grid-detail { grid-template-columns: 1fr; }
            .grid-detail .form-group:last-child { grid-column: span 1; }
            .totais-panel { grid-template-columns: 1fr 1fr; }
            .total-box.highlight { grid-column: span 2; text-align: center; border-top: 2px dashed #bbdefb; padding-top: 15px; margin-top: 5px; }
        }
    </style>
</head>
<body>

    <!-- Modal da Câmera -->
    <div id="camera-modal">
        <div id="reader"></div>
        <button class="btn-close-camera" onclick="pararCamera()">Cancelar / Fechar Câmera</button>
    </div>

    <header class="top-bar">
        <div class="top-bar-custom">
            <button id="menu-toggle" class="menu-toggle">☰</button>
            <div class="brand-container">
                <img src="<?php echo BASE_URL; ?>/assets/logo.png" alt="CPXB" class="header-logo-dash">
                <div class="brand-text">CPXB <span>ERP</span></div>
            </div>
        </div>
    </header>

    <div class="main-container">
        <?php include '../includes/sidebar.php'; ?>

        <main class="content">
            <div class="page-header">
                <div>
                    <h2>Lançamento de Pedido (Atacado/B2B)</h2>
                    <p style="color: var(--text-muted); margin-top: 5px;">Módulo logístico preparado para conversão em NFe, CTe e MDFe.</p>
                </div>
            </div>

            <div class="form-panel" id="headerPedido">
                <div class="form-grid">
                    <div class="section-title" style="margin-top: 0;">1. Dados do Cliente e Status</div>
                    
                    <div class="form-group span-2">
                        <label>Cliente (Destinatário) *</label>
                        <select id="cliente_id" class="form-control" required>
                            <option value="">Selecione o Cliente</option>
                            <?php while($c = $clientes->fetch()) { echo "<option value='{$c['id']}'>{$c['cpf_cnpj']} - {$c['nome_razao_social']}</option>"; } ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Status Operacional *</label>
                        <select id="status" class="form-control" required>
                            <option value="orcamento">Orçamento (Reserva)</option>
                            <option value="aprovado">Aprovado (Baixa Estoque)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Tipo de Frete (NFe) *</label>
                        <select id="tipo_frete" class="form-control">
                            <option value="0">0 - Remetente (CIF)</option>
                            <option value="1">1 - Destinatário (FOB)</option>
                        </select>
                    </div>

                    <div class="section-title">2. Logística (Base para CTe/MDFe)</div>
                    
                    <div class="form-group span-2">
                        <label>Veículo de Transporte (Placa)</label>
                        <select id="veiculo_id" class="form-control">
                            <option value="">Sem veículo alocado (Retirada ou Terceiro)</option>
                            <?php while($v = $veiculos->fetch()) { echo "<option value='{$v['id']}'>{$v['placa']} ({$v['tipo_veiculo']})</option>"; } ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Qtd. Volumes</label>
                        <input type="number" id="volumes" class="form-control" value="0">
                    </div>
                    <div class="form-group">
                        <label>Peso Bruto (KG)</label>
                        <input type="number" step="0.001" id="peso_bruto" class="form-control" value="0.000">
                    </div>
                    <div class="form-group">
                        <label>Peso Líquido (KG)</label>
                        <input type="number" step="0.001" id="peso_liquido" class="form-control" value="0.000">
                    </div>
                    <div class="form-group">
                        <label>Valor do Frete (R$)</label>
                        <input type="number" step="0.01" id="valor_frete" class="form-control" value="0.00" oninput="calcularTotais()">
                    </div>
                    <div class="form-group">
                        <label>Desconto Global (R$)</label>
                        <input type="number" step="0.01" id="valor_desconto" class="form-control" value="0.00" oninput="calcularTotais()">
                    </div>
                    <div class="form-group span-4">
                        <label>Observações / Informações Complementares (Sefaz)</label>
                        <input type="text" id="observacoes" class="form-control uppercase" maxlength="255" oninput="window.forcarMaiuscula(this)">
                    </div>
                </div>
            </div>

            <div class="section-title" style="margin-top: 20px; margin-bottom: 15px; font-size: 1.2rem;">3. Inserção de Itens no Pedido</div>
            
            <div class="grid-detail">
                <div class="form-group autocomplete-container">
                    <label>Código de Barras ou Descrição</label>
                    <div class="busca-wrapper">
                        <input type="text" id="prod_busca" class="form-control" placeholder="Digite ou leia o código..." autocomplete="off">
                        <button class="btn-camera-small" onclick="iniciarCamera()" title="Ler Código de Barras">📷</button>
                    </div>
                    <input type="hidden" id="prod_id_selecionado">
                    <div id="prod_resultados" class="autocomplete-results"></div>
                </div>
                <div class="form-group">
                    <label>Estoque (Ref.)</label>
                    <input type="text" id="prod_estoque" class="form-control" disabled style="background:#f5f5f5; font-weight: bold; text-align: center;">
                </div>
                <div class="form-group">
                    <label>Quantidade</label>
                    <input type="number" step="0.001" id="prod_qtd" class="form-control" value="1">
                </div>
                <div class="form-group">
                    <label>Valor Unt (R$)</label>
                    <input type="number" step="0.01" id="prod_preco" class="form-control">
                </div>
                <div class="form-group">
                    <button class="btn-add" onclick="adicionarItem()">+ INCLUIR ITEM</button>
                </div>
            </div>

            <div class="table-responsive">
                <table class="data-table" id="tabelaItens">
                    <thead>
                        <tr>
                            <th>Código</th>
                            <th>Descrição do Produto</th>
                            <th style="text-align:center;">UN</th>
                            <th style="text-align:right;">Quantidade</th>
                            <th style="text-align:right;">Vl. Unitário</th>
                            <th style="text-align:right;">Subtotal</th>
                            <th style="width:60px; text-align:center;">Ação</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr><td colspan="7" style="text-align: center; color: #999; padding: 20px;">Nenhum item no pedido.</td></tr>
                    </tbody>
                </table>
            </div>

            <div class="totais-panel">
                <div class="total-box">
                    <label>Total Produtos</label>
                    <span id="lbl_produtos">R$ 0,00</span>
                </div>
                <div class="total-box">
                    <label>Frete (+)</label>
                    <span id="lbl_frete">R$ 0,00</span>
                </div>
                <div class="total-box">
                    <label>Descontos (-)</label>
                    <span id="lbl_desconto" style="color: #c62828;">R$ 0,00</span>
                </div>
                <div class="total-box highlight">
                    <label>TOTAL DO PEDIDO</label>
                    <span id="lbl_total">R$ 0,00</span>
                </div>
            </div>

            <!-- BOTÃO DE AÇÃO MOVIDO PARA O FINAL -->
            <div style="margin-top: 25px; text-align: right;">
                <button class="btn-finalizar-pedido" id="btnSalvarPedido" onclick="salvarPedido()">✔ FINALIZAR E GRAVAR PEDIDO</button>
            </div>

        </main>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        const produtosDB = <?php echo $produtos_json; ?>;
        let carrinho = [];
        let html5QrCode = null;
        
        // ==========================================
        // MOTOR DE AUTOCOMPLETE (Pesquisa Rápida)
        // ==========================================
        const inputBusca = document.getElementById('prod_busca');
        const resultadosBox = document.getElementById('prod_resultados');
        let selectedIndex = -1;

        inputBusca.addEventListener('input', function() {
            const termo = this.value.toLowerCase().trim();
            resultadosBox.innerHTML = '';
            selectedIndex = -1;

            if (termo.length < 2) {
                resultadosBox.style.display = 'none';
                return;
            }

            const filtrados = produtosDB.filter(p => 
                p.descricao.toLowerCase().includes(termo) || 
                (p.codigo_barras && p.codigo_barras.includes(termo))
            ).slice(0, 10);

            if (filtrados.length > 0) {
                // Autoselect se bipou código de barras exato
                if (filtrados.length === 1 && filtrados[0].codigo_barras === this.value.trim()) {
                    selecionarProduto(filtrados[0]);
                    return;
                }

                filtrados.forEach((p, index) => {
                    const div = document.createElement('div');
                    div.className = 'autocomplete-item';
                    div.innerHTML = `<strong>${p.descricao}</strong><span>Cód: ${p.codigo_barras || 'N/A'} | R$ ${parseFloat(p.preco_venda).toFixed(2).replace('.',',')}</span>`;
                    div.onclick = () => selecionarProduto(p);
                    resultadosBox.appendChild(div);
                });
                resultadosBox.style.display = 'block';
            } else {
                resultadosBox.style.display = 'none';
            }
        });

        inputBusca.addEventListener('keydown', function(e) {
            const items = resultadosBox.getElementsByClassName('autocomplete-item');
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                selectedIndex++;
                if (selectedIndex >= items.length) selectedIndex = 0;
                atualizarSelecaoVisual(items);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                selectedIndex--;
                if (selectedIndex < 0) selectedIndex = items.length - 1;
                atualizarSelecaoVisual(items);
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (selectedIndex > -1) {
                    items[selectedIndex].click();
                } else if (items.length === 1) {
                    items[0].click();
                }
            } else if (e.key === 'Escape') {
                resultadosBox.style.display = 'none';
            }
        });

        function atualizarSelecaoVisual(items) {
            Array.from(items).forEach(item => item.classList.remove('active'));
            if (items[selectedIndex]) items[selectedIndex].classList.add('active');
        }

        function selecionarProduto(p) {
            document.getElementById('prod_id_selecionado').value = p.id;
            document.getElementById('prod_busca').value = p.descricao;
            document.getElementById('prod_preco').value = parseFloat(p.preco_venda).toFixed(2);
            document.getElementById('prod_estoque').value = parseFloat(p.estoque_atual).toFixed(3) + ' ' + p.unidade_medida;
            resultadosBox.style.display = 'none';
            
            document.getElementById('prod_qtd').focus();
            document.getElementById('prod_qtd').select();
        }

        document.addEventListener('click', function(e) {
            if (e.target !== inputBusca && e.target !== resultadosBox) {
                resultadosBox.style.display = 'none';
            }
        });

        document.getElementById('prod_qtd').addEventListener('keypress', function(e) { if(e.key === 'Enter') adicionarItem(); });
        document.getElementById('prod_preco').addEventListener('keypress', function(e) { if(e.key === 'Enter') adicionarItem(); });

        // ==========================================
        // LÓGICA DO CARRINHO
        // ==========================================
        function adicionarItem() {
            const id = document.getElementById('prod_id_selecionado').value;
            const qtd = parseFloat(document.getElementById('prod_qtd').value);
            const preco = parseFloat(document.getElementById('prod_preco').value);

            if (!id || isNaN(qtd) || qtd <= 0 || isNaN(preco)) {
                alert('Busque e selecione um produto válido, informe a quantidade e o preço.');
                return;
            }

            const p = produtosDB.find(x => x.id == id);
            
            const index = carrinho.findIndex(item => item.id == id);
            if (index > -1) {
                carrinho[index].quantidade += qtd;
                carrinho[index].preco = preco; 
            } else {
                carrinho.push({
                    id: p.id,
                    codigo: p.codigo_barras,
                    descricao: p.descricao,
                    unidade: p.unidade_medida,
                    quantidade: qtd,
                    preco: preco
                });
            }

            document.getElementById('prod_id_selecionado').value = '';
            document.getElementById('prod_busca').value = '';
            document.getElementById('prod_preco').value = '';
            document.getElementById('prod_estoque').value = '';
            document.getElementById('prod_qtd').value = '1';
            
            renderizarGrid();
            document.getElementById('prod_busca').focus();
        }

        function removerItem(index) {
            carrinho.splice(index, 1);
            renderizarGrid();
        }

        function renderizarGrid() {
            const tbody = document.querySelector('#tabelaItens tbody');
            tbody.innerHTML = '';
            
            if (carrinho.length === 0) {
                tbody.innerHTML = '<tr><td colspan="7" style="text-align: center; color: #999; padding: 20px;">Nenhum item no pedido.</td></tr>';
                calcularTotais();
                return;
            }

            carrinho.forEach((item, index) => {
                const sub = item.quantidade * item.preco;
                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td style="font-family: monospace; font-size: 0.9rem;">${item.codigo || '-'}</td>
                    <td><strong>${item.descricao}</strong></td>
                    <td style="text-align:center;">${item.unidade}</td>
                    <td style="text-align:right; font-weight:bold;">${item.quantidade.toFixed(3)}</td>
                    <td style="text-align:right;">R$ ${item.preco.toFixed(2).replace('.', ',')}</td>
                    <td style="text-align:right; color:#2e7d32; font-weight:bold;">R$ ${sub.toFixed(2).replace('.', ',')}</td>
                    <td style="text-align:center;"><button class="btn-remove" onclick="removerItem(${index})" title="Remover Item">X</button></td>
                `;
                tbody.appendChild(tr);
            });
            calcularTotais();
        }

        function calcularTotais() {
            let totalProdutos = 0;
            carrinho.forEach(item => totalProdutos += (item.quantidade * item.preco));

            const frete = parseFloat(document.getElementById('valor_frete').value) || 0;
            const desc = parseFloat(document.getElementById('valor_desconto').value) || 0;
            
            const totalGeral = (totalProdutos + frete) - desc;

            document.getElementById('lbl_produtos').innerText = `R$ ${totalProdutos.toFixed(2).replace('.', ',')}`;
            document.getElementById('lbl_frete').innerText = `R$ ${frete.toFixed(2).replace('.', ',')}`;
            document.getElementById('lbl_desconto').innerText = `R$ ${desc.toFixed(2).replace('.', ',')}`;
            document.getElementById('lbl_total').innerText = `R$ ${totalGeral.toFixed(2).replace('.', ',')}`;
        }

        // ==========================================
        // CÂMERA MOBILE (HTML5 QRCODE)
        // ==========================================
        function iniciarCamera() {
            document.getElementById('camera-modal').style.display = 'flex';
            html5QrCode = new Html5Qrcode("reader");
            
            html5QrCode.start(
                { facingMode: "environment" }, 
                { fps: 10, qrbox: 250 },
                (codigoLido) => {
                    pararCamera();
                    document.getElementById('prod_busca').value = codigoLido;
                    document.getElementById('prod_busca').dispatchEvent(new Event('input'));
                },
                (erro) => {}
            ).catch(err => {
                alert("Erro ao acessar câmera: Permissão negada ou hardware não detectado.");
                pararCamera();
            });
        }

        function pararCamera() {
            if (html5QrCode) {
                html5QrCode.stop().then(() => {
                    html5QrCode.clear();
                }).catch(err => {});
            }
            document.getElementById('camera-modal').style.display = 'none';
            document.getElementById('prod_busca').focus();
        }

        // ==========================================
        // SALVAR PEDIDO
        // ==========================================
        function salvarPedido() {
            const cliente_id = document.getElementById('cliente_id').value;
            if (!cliente_id) { alert('Selecione um cliente para o pedido.'); document.getElementById('cliente_id').focus(); return; }
            if (carrinho.length === 0) { alert('O pedido precisa ter pelo menos um item faturado.'); document.getElementById('prod_busca').focus(); return; }

            const btn = document.getElementById('btnSalvarPedido');
            btn.disabled = true;
            btn.innerText = 'PROCESSANDO...';

            const payload = {
                acao: 'salvar_pedido',
                cliente_id: cliente_id,
                veiculo_id: document.getElementById('veiculo_id').value,
                status: document.getElementById('status').value,
                tipo_frete: document.getElementById('tipo_frete').value,
                valor_frete: document.getElementById('valor_frete').value || 0,
                valor_desconto: document.getElementById('valor_desconto').value || 0,
                peso_bruto: document.getElementById('peso_bruto').value || 0,
                peso_liquido: document.getElementById('peso_liquido').value || 0,
                volumes: document.getElementById('volumes').value || 0,
                observacoes: document.getElementById('observacoes').value,
                itens: carrinho
            };

            fetch('pedidos.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            })
            .then(res => res.json())
            .then(data => {
                if (data.status === 'success') {
                    alert(`Pedido Nº ${data.numero_pedido} gerado com sucesso!`);
                    window.location.reload(); 
                } else {
                    alert(data.message || 'Erro desconhecido.');
                    btn.disabled = false;
                    btn.innerText = '✔ FINALIZAR E GRAVAR PEDIDO';
                }
            })
            .catch(err => {
                alert('Falha de comunicação com o servidor ERP.');
                btn.disabled = false;
                btn.innerText = '✔ FINALIZAR E GRAVAR PEDIDO';
            });
        }
    </script>
</body>
</html>
