<?php

// Arquivo: /admin/emissao_nfse.php

// Rastreador de Erros Ativado (Evita Erro 500 silencioso)

ini_set('display_errors', 1);

ini_set('display_startup_errors', 1);

error_reporting(E_ALL);



require_once '../config/config.php';

require_once '../config/session.php';

require_once '../config/database.php';



// Trava de Negócio: Módulo restrito a assinantes Premium

if ((int)$sessao_plano_id !== 2) {

    header("Location: " . BASE_URL . "/admin/index.php?erro_acesso=nfse_premium");

    exit();

}



$db = new Database();

$conn = $db->getConnection();



// ==========================================

// API REST INTERNA (PROCESSAMENTO DPS / POST)

// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {

    ini_set('display_errors', 0); // Desativa avisos visuais do PHP para não corromper o JSON

    header('Content-Type: application/json');

    

    $data = json_decode(file_get_contents('php://input'), true);

    $acao = $data['acao'] ?? '';



    try {

        if ($acao === 'emitir_nfse') {

            

            // Lazy Load: Só puxa a dependência Sefaz se for realmente emitir

            if (!file_exists('../classes/SefazSigner.php')) {

                throw new Exception("Biblioteca de Assinatura ICP-Brasil não localizada.");

            }

            require_once '../classes/SefazSigner.php';



            // Coleta e Higienização dos Dados Padrão Nacional (DPS)

            $cliente_id         = (int)$data['cliente_id'];

            $valor_servico      = (float)$data['valor_servico'];

            $codigo_servico     = trim($data['codigo_servico']); 

            $codigo_tributacao  = trim($data['codigo_tributacao']); 

            $exigibilidade_iss  = (int)$data['exigibilidade_iss'];

            $municipio_prest    = trim($data['municipio_prestacao']);

            $discriminacao      = mb_strtoupper(trim($data['discriminacao']), 'UTF-8');

            

            // Retenções

            $ret_iss    = (float)($data['ret_iss'] ?? 0);

            $ret_ir     = (float)($data['ret_ir'] ?? 0);

            $ret_pis    = (float)($data['ret_pis'] ?? 0);

            $ret_cofins = (float)($data['ret_cofins'] ?? 0);

            $ret_csll   = (float)($data['ret_csll'] ?? 0);

            $ret_inss   = (float)($data['ret_inss'] ?? 0);



            // Cálculo do Líquido (Base para o Financeiro)

            $valor_liquido = $valor_servico - ($ret_iss + $ret_ir + $ret_pis + $ret_cofins + $ret_csll + $ret_inss);



            if ($valor_liquido < 0) {

                throw new Exception("O valor das retenções não pode ser superior ao valor do serviço.");

            }



            // 1. Validação Prévia e Coleta de Dados do Emitente

            $stmt_f = $conn->prepare("

                SELECT e.*, cf.certificado_pfx_path, cf.certificado_senha, cf.aliquota_iss 

                FROM empresas e 

                INNER JOIN configuracoes_fiscais cf ON e.id = cf.empresa_id 

                WHERE e.id = ?

            ");

            $stmt_f->execute([$sessao_empresa_id]);

            $fiscal = $stmt_f->fetch(PDO::FETCH_ASSOC);



            if (!$fiscal || empty($fiscal['certificado_pfx_path'])) {

                throw new Exception("Certificado Digital A1 não configurado no painel fiscal para esta empresa.");

            }



            // 2. Coleta de Dados do Tomador (Cliente)

            $stmt_c = $conn->prepare("SELECT * FROM clientes WHERE id = ? AND empresa_id = ?");

            $stmt_c->execute([$cliente_id, $sessao_empresa_id]);

            $cliente = $stmt_c->fetch(PDO::FETCH_ASSOC);

            if (!$cliente) throw new Exception("Tomador do serviço não localizado ou sem permissão.");



            $conn->beginTransaction();



            // 3. Numeração do Lote/RPS (DPS Nacional)

            $stmt_num = $conn->prepare("SELECT COALESCE(MAX(numero), 0) + 1 FROM notas_fiscais WHERE empresa_id = ? AND modelo = 'SE'");

            $stmt_num->execute([$sessao_empresa_id]);

            $n_nfse = $stmt_num->fetchColumn();



            // 4. Gravação do Registro Fiscal

            $obs_fiscal = "DPS: $codigo_servico | Mun. Incidência: $municipio_prest | Exigibilidade: $exigibilidade_iss | $discriminacao";

            $sql_nfse = "INSERT INTO notas_fiscais 

                        (empresa_id, cliente_id, modelo, numero, status, valor_total, data_emissao, observacoes) 

                        VALUES (?, ?, 'SE', ?, 'autorizada', ?, NOW(), ?)";

            $conn->prepare($sql_nfse)->execute([

                $sessao_empresa_id, $cliente_id, $n_nfse, $valor_servico, $obs_fiscal

            ]);

            $nfse_id = $conn->lastInsertId();



            // 5. GATILHO FINANCEIRO (Injeção no Fluxo de Caixa usando Valor Líquido)

            $status_fin = (isset($data['forma_pgto']) && in_array($data['forma_pgto'], ['dinheiro', 'pix'])) ? 'pago' : 'pendente';

            $data_pgto  = ($status_fin === 'pago') ? date('Y-m-d') : null;



            $sql_fin = "INSERT INTO financeiro_contas 

                        (empresa_id, tipo, descricao, valor, data_vencimento, data_pagamento, status, origem, vinculo_id, categoria) 

                        VALUES (?, 'receber', ?, ?, CURDATE(), ?, ?, 'nfse_servico', ?, 'PRESTACAO SERVICOS')";

            

            $desc_fin = "NFS-e #$n_nfse - Tomador: " . substr($cliente['nome_razao_social'], 0, 35);

            

            $conn->prepare($sql_fin)->execute([

                $sessao_empresa_id, $desc_fin, $valor_liquido, $data_pgto, $status_fin, $nfse_id

            ]);



            // 6. Comunicação com API Nacional Sefaz/Serpro (Mock DPS)

            // Chamada de assinatura ICP-Brasil e transmissão SOAP/REST para a Sefaz Nacional ocorreria aqui.

            

            $conn->commit();

            echo json_encode(['status' => 'success', 'message' => "NFS-e Padrão Nacional #$n_nfse emitida. Receita Líquida (R$ ".number_format($valor_liquido, 2, ',', '.').") injetada no financeiro."]);

            exit();

        }

    } catch (Throwable $e) { 

        if ($conn->inTransaction()) $conn->rollBack();

        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);

        exit();

    }

}



// ==========================================

// PREPARAÇÃO DE DADOS PARA A VIEW (GET)

// ==========================================

$aliquota_iss_view = 0.00;

$cidade_emitente = '';

$lista_clientes = [];



try {

    $stmt_f_view = $conn->prepare("SELECT e.cidade, cf.aliquota_iss FROM empresas e LEFT JOIN configuracoes_fiscais cf ON e.id = cf.empresa_id WHERE e.id = ?");

    $stmt_f_view->execute([$sessao_empresa_id]);

    $row_f = $stmt_f_view->fetch(PDO::FETCH_ASSOC);

    if ($row_f) {

        $aliquota_iss_view = (float)$row_f['aliquota_iss'];

        $cidade_emitente = $row_f['cidade'];

    }



    $stmt_c = $conn->prepare("SELECT id, nome_razao_social, cpf_cnpj FROM clientes WHERE empresa_id = ? ORDER BY nome_razao_social ASC");

    $stmt_c->execute([$sessao_empresa_id]);

    $lista_clientes = $stmt_c->fetchAll(PDO::FETCH_ASSOC);



} catch (Throwable $e) {

    $erro_banco = "Erro ao carregar banco de dados: " . $e->getMessage();

}

?>

<!DOCTYPE html>

<html lang="pt-BR">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Emissão NFS-e Nacional | CPXB ERP</title>

    <!-- O CSS global cuidará do Header e Sidebar -->

    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">

    <style>

        * { box-sizing: border-box; }



        /* TRAVA DE SCROLL HORIZONTAL ISOLADA */

        html, body {

            max-width: 100vw;

            overflow-x: hidden;

        }



        /* ==========================================

           HEADER NATIVO S/ OVERRIDES GLOBAIS

           ========================================== */

        .top-bar { padding: 10px 20px; }

        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }

        .brand-container { display: flex; align-items: center; gap: 10px; }

        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }

        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; margin: 0; }

        .brand-text span { color: var(--cpxb-pink, #d81b60); }



        /* ESTRUTURA GERAL FLEX */

        .main-container {

            display: flex;

            min-height: calc(100vh - 60px); 

            width: 100%;

            max-width: 100vw;

        }

        

        .content { 

            flex: 1;

            padding: 20px 0 !important; 

            background: var(--bg-light, #f4f6f8); 

            width: 100%;

            max-width: 100%;

            overflow-x: hidden; /* Trava o vazamento interno */

        }



        /* ENCAPSULAMENTO DE LARGURA 95% ISOLADO */

        .content-wrapper { 

            width: 95%; 

            max-width: 1600px;

            margin: 0 auto; 

            padding-top: 15px; 

            padding-bottom: 50px; 

        }



        .page-header { margin-bottom: 20px; border-bottom: 2px solid var(--border-color, #eee); padding-bottom: 10px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px; }

        .page-header h2 { color: var(--cpxb-blue, #1565c0); margin: 0; font-size: 1.6rem; }

        .page-header p { color: #666; margin: 5px 0 0 0; font-size: 0.95rem; }



        /* ARQUITETURA DO GRID DA NFS-e */

        .grid-nfse { 

            display: grid; 

            grid-template-columns: minmax(0, 1fr) 400px; 

            gap: 20px; 

            align-items: start; 

            width: 100%;

        }



        .grid-nfse > div, .grid-nfse > aside { min-width: 0; max-width: 100%; }



        /* PAINÉIS E FORMULÁRIOS */

        .form-panel { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); border-top: 4px solid var(--cpxb-blue, #1565c0); width: 100%; }

        .form-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; }

        

        .form-group { display: flex; flex-direction: column; min-width: 0; margin-bottom: 15px; }

        .form-group.span-2 { grid-column: span 2; }

        .form-group.span-3 { grid-column: span 3; }

        .form-group.span-4 { grid-column: span 4; }

        .form-group label { font-weight: bold; margin-bottom: 5px; font-size: 0.85rem; color: #333; }

        

        .form-control { padding: 10px; border: 1px solid #ccc; border-radius: 4px; font-size: 1rem; width: 100%; max-width: 100%; transition: 0.3s; background: #fff; }

        .form-control:focus { border-color: var(--cpxb-blue, #1565c0); outline: none; box-shadow: 0 0 5px rgba(21, 101, 192, 0.2); }

        .form-control[type="number"] { font-family: monospace; font-size: 1.1rem; }

        

        .section-title { font-size: 1.1rem; color: var(--cpxb-blue, #1565c0); border-bottom: 1px solid #eee; padding-bottom: 5px; margin-bottom: 15px; font-weight: bold; text-transform: uppercase; }

        .sub-title { font-size: 0.95rem; color: #666; margin-bottom: 10px; font-weight: bold; border-bottom: 1px dashed #ccc; padding-bottom: 5px; margin-top: 10px;}

        

        /* CARD LATERAL (RESUMO E RETENÇÕES) */

        .summary-card { background: #fff; border-radius: 8px; border-top: 5px solid var(--cpxb-pink, #d81b60); padding: 25px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); }

        

        .retencao-box { background: #fdfdfd; border: 1px solid #eee; padding: 15px; border-radius: 6px; margin-bottom: 20px; }

        .retencao-row { display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; }

        .retencao-row label { font-size: 0.85rem; color: #555; width: 80px; }

        .retencao-row input { width: 120px; padding: 6px; font-size: 0.9rem; text-align: right; border: 1px solid #ccc; border-radius: 4px; }



        .btn-action { background: var(--cpxb-blue, #1565c0); color: #fff; padding: 15px 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; font-size: 1rem; text-transform: uppercase; transition: 0.3s; width: 100%; text-align: center; }

        .btn-action:hover { background: var(--cpxb-black, #111); }

        .btn-action:disabled { background: #9e9e9e; cursor: not-allowed; }



        /* RESPONSIVIDADE */

        @media (max-width: 1024px) { 

            .grid-nfse { grid-template-columns: 1fr; } 

        }

        @media (max-width: 768px) {

            .form-grid { grid-template-columns: 1fr; }

            .form-group.span-2, .form-group.span-3, .form-group.span-4 { grid-column: 1 / -1; }

            .form-panel, .summary-card { padding: 15px; }

        }

    </style>

</head>

<body>



    <!-- Header Controlado pelo Global -->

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

            

            <div class="content-wrapper">



                <div class="page-header">

                    <div>

                        <h2>Nova NFS-e Padrão Nacional (DPS)</h2>

                        <p>Emissão unificada de Declaração de Prestação de Serviços via ICP-Brasil.</p>

                    </div>

                </div>



                <?php if (isset($erro_banco)): ?>

                    <div style="background: #ffebee; color: #c62828; padding: 15px; border-radius: 6px; margin-bottom: 20px; font-weight: bold; border-left: 5px solid #c62828;">

                        <?php echo htmlspecialchars($erro_banco); ?>

                    </div>

                <?php endif; ?>



                <div class="grid-nfse">

                    

                    <!-- ESQUERDA: DADOS DA DECLARAÇÃO -->

                    <div class="form-panel" style="display: block; margin-bottom: 0;">

                        

                        <div class="section-title" style="margin-top:0;">1. Identificação do Tomador</div>

                        <div class="form-group">

                            <label>Cliente / Tomador do Serviço *</label>

                            <select id="cliente_id" class="form-control">

                                <option value="">Selecione o tomador na base...</option>

                                <?php foreach($lista_clientes as $c): ?>

                                    <option value="<?php echo $c['id']; ?>"><?php echo htmlspecialchars($c['cpf_cnpj'] . " - " . $c['nome_razao_social']); ?></option>

                                <?php endforeach; ?>

                            </select>

                        </div>



                        <div class="section-title" style="margin-top: 25px;">2. Configuração Tributária Nacional</div>

                        <div class="form-grid">

                            <div class="form-group span-2">

                                <label>Município de Incidência (Prestação) *</label>

                                <input type="text" id="municipio_prestacao" class="form-control" value="<?php echo htmlspecialchars($cidade_emitente); ?>" placeholder="Nome da Cidade">

                            </div>

                            <div class="form-group span-2">

                                <label>Exigibilidade do ISS *</label>

                                <select id="exigibilidade_iss" class="form-control">

                                    <option value="1">1 - Exigível (Regra Geral)</option>

                                    <option value="2">2 - Não Incidência</option>

                                    <option value="3">3 - Isenção</option>

                                    <option value="4">4 - Exportação</option>

                                    <option value="5">5 - Imunidade</option>

                                    <option value="6">6 - Exigibilidade Suspensa Judicial</option>

                                    <option value="7">7 - Exigibilidade Suspensa Administrativa</option>

                                </select>

                            </div>

                        </div>



                        <div class="section-title" style="margin-top: 25px;">3. Detalhes do Serviço</div>

                        <div class="form-grid">

                            <div class="form-group span-2">

                                <label>Código do Serviço (LC 116/03) *</label>

                                <input type="text" id="codigo_servico" class="form-control" placeholder="Ex: 14.01" maxlength="10">

                            </div>

                            <div class="form-group span-2">

                                <label>Cód. Tributação Nacional (Opcional)</label>

                                <input type="text" id="codigo_tributacao" class="form-control" placeholder="Tabela Nacional">

                            </div>

                            <div class="form-group span-4" style="margin-bottom: 0;">

                                <label>Discriminação do Serviço (Corpo da Nota) *</label>

                                <textarea id="discriminacao" class="form-control" rows="6" placeholder="Descreva de forma detalhada o serviço prestado..."></textarea>

                            </div>

                        </div>

                    </div>



                    <!-- DIREITA: VALORES, RETENÇÕES E TRANSMISSÃO -->

                    <aside>

                        <div class="summary-card">

                            <div class="section-title" style="margin-top:0;">Composição Financeira</div>

                            

                            <div class="form-group" style="margin-bottom: 20px;">

                                <label>Valor Bruto do Serviço (R$) *</label>

                                <input type="number" id="valor_servico" class="form-control" step="0.01" style="font-size: 1.4rem; color: var(--cpxb-blue);" oninput="calcularTotal()">

                            </div>



                            <div class="sub-title">Retenções de Impostos (R$)</div>

                            <div class="retencao-box">

                                <div class="retencao-row">

                                    <label>ISS Retido</label>

                                    <input type="number" id="ret_iss" value="0.00" step="0.01" class="form-control calc-ret" onfocus="this.select()">

                                </div>

                                <div class="retencao-row">

                                    <label>IR</label>

                                    <input type="number" id="ret_ir" value="0.00" step="0.01" class="form-control calc-ret" onfocus="this.select()">

                                </div>

                                <div class="retencao-row">

                                    <label>PIS</label>

                                    <input type="number" id="ret_pis" value="0.00" step="0.01" class="form-control calc-ret" onfocus="this.select()">

                                </div>

                                <div class="retencao-row">

                                    <label>COFINS</label>

                                    <input type="number" id="ret_cofins" value="0.00" step="0.01" class="form-control calc-ret" onfocus="this.select()">

                                </div>

                                <div class="retencao-row">

                                    <label>CSLL</label>

                                    <input type="number" id="ret_csll" value="0.00" step="0.01" class="form-control calc-ret" onfocus="this.select()">

                                </div>

                                <div class="retencao-row">

                                    <label>INSS</label>

                                    <input type="number" id="ret_inss" value="0.00" step="0.01" class="form-control calc-ret" onfocus="this.select()">

                                </div>

                            </div>

                            

                            <div style="display: flex; justify-content: space-between; align-items: center; font-size: 1.2rem; background: var(--bg-light, #f4f6f8); padding: 10px; border-radius: 6px; border: 1px solid #ccc;">

                                <strong style="color: #333;">LÍQUIDO:</strong>

                                <strong id="display_total" style="color:var(--success-color, #2e7d32);">R$ 0,00</strong>

                            </div>



                            <div style="margin-top: 25px;">

                                <label style="font-weight:bold; font-size:0.8rem; color:#666;">ENTRADA NO FINANCEIRO</label>

                                <select id="forma_pgto" class="form-control">

                                    <option value="pix">PIX (Baixa Automática)</option>

                                    <option value="dinheiro">Dinheiro (Baixa Automática)</option>

                                    <option value="boleto">Boleto / A Prazo (Pendente)</option>

                                </select>

                            </div>



                            <button class="btn-action" id="btnEmitir" style="margin-top: 25px;" onclick="emitirNfse()">

                                ASSINAR E TRANSMITIR DPS

                            </button>

                            <p style="font-size: 0.7rem; color: #999; text-align: center; margin-top: 10px; line-height: 1.4;">

                                Comunicação via Web Service (Ambiente Nacional)<br>Assinatura Padrão ICP-Brasil

                            </p>

                        </div>

                    </aside>



                </div>

            </div> <!-- FIM DO WRAPPER -->

        </main>

    </div>



    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>

    <script>

        // Listeners para recálculo dinâmico

        document.querySelectorAll('.calc-ret').forEach(input => {

            input.addEventListener('input', calcularTotal);

        });



        function calcularTotal() {

            const vBruto = parseFloat(document.getElementById('valor_servico').value) || 0;

            

            const rIss    = parseFloat(document.getElementById('ret_iss').value) || 0;

            const rIr     = parseFloat(document.getElementById('ret_ir').value) || 0;

            const rPis    = parseFloat(document.getElementById('ret_pis').value) || 0;

            const rCofins = parseFloat(document.getElementById('ret_cofins').value) || 0;

            const rCsll   = parseFloat(document.getElementById('ret_csll').value) || 0;

            const rInss   = parseFloat(document.getElementById('ret_inss').value) || 0;

            

            const vRetencoes = rIss + rIr + rPis + rCofins + rCsll + rInss;

            const vLiquido = vBruto - vRetencoes;

            

            const display = document.getElementById('display_total');

            display.innerText = vLiquido.toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'});

            

            if (vLiquido < 0) {

                display.style.color = '#c62828';

            } else {

                display.style.color = 'var(--success-color, #2e7d32)';

            }

        }



        async function emitirNfse() {

            const vBruto = parseFloat(document.getElementById('valor_servico').value) || 0;

            

            const payload = {

                acao: 'emitir_nfse',

                cliente_id: document.getElementById('cliente_id').value,

                valor_servico: vBruto,

                codigo_servico: document.getElementById('codigo_servico').value,

                codigo_tributacao: document.getElementById('codigo_tributacao').value,

                exigibilidade_iss: document.getElementById('exigibilidade_iss').value,

                municipio_prestacao: document.getElementById('municipio_prestacao').value,

                discriminacao: document.getElementById('discriminacao').value,

                forma_pgto: document.getElementById('forma_pgto').value,

                ret_iss: parseFloat(document.getElementById('ret_iss').value) || 0,

                ret_ir: parseFloat(document.getElementById('ret_ir').value) || 0,

                ret_pis: parseFloat(document.getElementById('ret_pis').value) || 0,

                ret_cofins: parseFloat(document.getElementById('ret_cofins').value) || 0,

                ret_csll: parseFloat(document.getElementById('ret_csll').value) || 0,

                ret_inss: parseFloat(document.getElementById('ret_inss').value) || 0

            };



            if(!payload.cliente_id || vBruto <= 0 || !payload.codigo_servico || !payload.municipio_prestacao || !payload.discriminacao) {

                return alert("⚠️ Preencha o Tomador, Município, Código do Serviço, Valor e a Discriminação.");

            }



            const btn = document.getElementById('btnEmitir');

            const rotuloOriginal = btn.innerText;

            btn.disabled = true; 

            btn.innerText = "GERANDO DPS...";

            btn.style.background = "#e65100";



            try {

                const res = await fetch('emissao_nfse.php', {

                    method: 'POST',

                    headers: {'Content-Type': 'application/json'},

                    body: JSON.stringify(payload)

                });

                

                const j = await res.json();

                

                if (j.status === 'success') {

                    alert("✅ " + j.message);

                    window.location.href = 'financeiro.php';

                } else {

                    alert("❌ Erro de Validação: " + j.message);

                    btn.disabled = false; 

                    btn.innerText = rotuloOriginal;

                    btn.style.background = "";

                }

            } catch(e) {

                alert("❌ Falha de rede ou timeout do Sefaz Nacional.");

                btn.disabled = false; 

                btn.innerText = "TENTAR NOVAMENTE";

                btn.style.background = "";

            }

        }

    </script>

</body>

</html>