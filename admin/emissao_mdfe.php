<?php
// Arquivo: /admin/emissao_mdfe.php
// Rastreador de Erros Ativado (Evita Erro 500 silencioso)
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

// Trava de Negócio: MDFe é recurso Premium
if (!in_array((int)$sessao_plano_id, [2, 3])) {
    header("Location: index.php");
    exit();
}

$db = new Database();
$conn = $db->getConnection();

// ==========================================
// FUNÇÕES DE APOIO (PADRÃO FISCAL)
// ==========================================
function getCodigoUF($uf) {
    $ufs = ['RO'=>11, 'AC'=>12, 'AM'=>13, 'RR'=>14, 'PA'=>15, 'AP'=>16, 'TO'=>17, 'MA'=>21, 'PI'=>22, 'CE'=>23, 'RN'=>24, 'PB'=>25, 'PE'=>26, 'AL'=>27, 'SE'=>28, 'BA'=>29, 'MG'=>31, 'ES'=>32, 'RJ'=>33, 'SP'=>35, 'PR'=>41, 'SC'=>42, 'RS'=>43, 'MS'=>50, 'MT'=>51, 'GO'=>52, 'DF'=>53];
    return $ufs[strtoupper($uf)] ?? 35;
}

function gerarChaveMDFe($uf, $anoMes, $cnpj, $modelo, $serie, $numero, $tipoEmissao, $codigoNumerico) {
    $chave = sprintf("%02d%s%s%02d%03d%09d%1d%08d", $uf, $anoMes, $cnpj, $modelo, $serie, $numero, $tipoEmissao, $codigoNumerico);
    $soma = 0; $peso = 2;
    for ($i = strlen($chave) - 1; $i >= 0; $i--) {
        $soma += (int)$chave[$i] * $peso;
        $peso = ($peso == 9) ? 2 : $peso + 1;
    }
    $dv = 11 - ($soma % 11);
    $dv = ($dv >= 10) ? 0 : $dv;
    return $chave . $dv;
}

// ==========================================
// API REST INTERNA (AJAX / POST)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    ini_set('display_errors', 0); // Desativa avisos visuais para não corromper o JSON
    header('Content-Type: application/json');
    
    $data = json_decode(file_get_contents('php://input'), true);
    $acao = $data['acao'] ?? '';

    try {
        if ($acao === 'salvar_mdfe') {
            
            // Lazy Load: Só puxa a dependência Sefaz se for realmente emitir
            if (!file_exists('../classes/SefazSigner.php') || !file_exists('../classes/SefazTransmitter.php')) {
                throw new Exception("Módulos de Assinatura/Transmissão Sefaz não localizados.");
            }
            require_once '../classes/SefazSigner.php';
            require_once '../classes/SefazTransmitter.php';

            $conn->beginTransaction();

            // 1. Busca Dados Fiscais do Emitente (Tenant)
            $stmt_f = $conn->prepare("SELECT e.*, cf.certificado_pfx_path, cf.certificado_senha FROM empresas e INNER JOIN configuracoes_fiscais cf ON e.id = cf.empresa_id WHERE e.id = ?");
            $stmt_f->execute([$sessao_empresa_id]);
            $fiscal = $stmt_f->fetch(PDO::FETCH_ASSOC);

            if (!$fiscal || empty($fiscal['certificado_pfx_path'])) throw new Exception("Certificado A1 não localizado ou não configurado.");

            // 2. Coleta e Sanitização
            $uf_origem  = mb_strtoupper(trim($data['uf_origem']), 'UTF-8');
            $uf_destino = mb_strtoupper(trim($data['uf_destino']), 'UTF-8');
            $veiculo_id = (int)$data['veiculo_id'];
            $mot_cpf    = preg_replace('/\D/', '', $data['motorista_cpf']);
            $mot_nome   = mb_strtoupper(trim($data['motorista_nome']), 'UTF-8');
            $chaves     = $data['chaves_documentos'] ?? [];

            if (empty($chaves)) throw new Exception("É necessário vincular ao menos uma NFe ou CTe.");
            if (empty($uf_origem) || empty($uf_destino) || empty($mot_cpf)) throw new Exception("Preencha todos os campos obrigatórios da rota e motorista.");

            $stmt_v = $conn->prepare("SELECT * FROM veiculos WHERE id = ? AND empresa_id = ?");
            $stmt_v->execute([$veiculo_id, $sessao_empresa_id]);
            $veiculo = $stmt_v->fetch(PDO::FETCH_ASSOC);
            if (!$veiculo) throw new Exception("Veículo inválido ou não pertence à sua empresa.");

            // 3. Numeração e Chave
            $stmt_num = $conn->prepare("SELECT COALESCE(MAX(numero_mdfe), 0) + 1 FROM mdfe WHERE empresa_id = ?");
            $stmt_num->execute([$sessao_empresa_id]);
            $nMDF = $stmt_num->fetchColumn();

            $uf_cod = getCodigoUF($fiscal['estado']);
            $cnpj_limpo = preg_replace('/\D/', '', $fiscal['cpf_cnpj']);
            $cMDF = str_pad((string)rand(1, 99999999), 8, '0', STR_PAD_LEFT);
            $chave = gerarChaveMDFe($uf_cod, date('ym'), $cnpj_limpo, '58', '001', $nMDF, '1', $cMDF);

            // 4. XML Construction (Segurança: ENT_XML1)
            $xml_doc = "";
            foreach ($chaves as $c) {
                $ch_limpa = preg_replace('/\D/', '', $c['chave']);
                $tag = ($c['tipo'] === 'NFe') ? 'infNFe' : 'infCTe';
                $subtag = ($c['tipo'] === 'NFe') ? 'chNFe' : 'chCTe';
                $xml_doc .= "<$tag><$subtag>$ch_limpa</$subtag></$tag>";
            }

            $xml = '<?xml version="1.0" encoding="UTF-8"?>
            <MDFe xmlns="http://www.portalfiscal.inf.br/mdfe">
                <infMDFe versao="3.00" Id="MDFe'.$chave.'">
                    <ide>
                        <cUF>'.$uf_cod.'</cUF><tpAmb>2</tpAmb><tpEmit>1</tpEmit><tpTransp>1</tpTransp>
                        <mod>58</mod><serie>1</serie><nMDF>'.$nMDF.'</nMDF><cMDF>'.$cMDF.'</cMDF>
                        <cDV>'.substr($chave, -1).'</cDV><modal>1</modal><dhEmi>'.date('Y-m-d\TH:i:sP').'</dhEmi>
                        <tpEmis>1</tpEmis><procEmi>0</procEmi><verProc>CPXB_ERP_2.6</verProc>
                        <UFIni>'.$uf_origem.'</UFIni><UFFim>'.$uf_destino.'</UFFim>
                        <infMunCarrega><cMunCarrega>'.$uf_cod.'00000</cMunCarrega><xMunCarrega>MUNICIPIO ORIGEM</xMunCarrega></infMunCarrega>
                    </ide>
                    <emit>
                        <CNPJ>'.$cnpj_limpo.'</CNPJ><IE>ISENTO</IE><xNome>'.htmlspecialchars($fiscal['nome_razao_social'], ENT_XML1).'</xNome>
                        <enderEmit>
                            <xLgr>'.htmlspecialchars($fiscal['rua'], ENT_XML1).'</xLgr><nro>'.$fiscal['numero'].'</nro>
                            <xBairro>'.htmlspecialchars($fiscal['bairro'], ENT_XML1).'</xBairro><cMun>'.$uf_cod.'00000</cMun>
                            <xMun>'.htmlspecialchars($fiscal['cidade'], ENT_XML1).'</xMun><CEP>'.preg_replace('/\D/', '', $fiscal['cep']).'</CEP>
                            <UF>'.$fiscal['estado'].'</UF>
                        </enderEmit>
                    </emit>
                    <infDoc><infMunDescarga><cMunDescarga>'.getCodigoUF($uf_destino).'00000</cMunDescarga><xMunDescarga>MUNICIPIO DESTINO</xMunDescarga>'.$xml_doc.'</infMunDescarga></infDoc>
                    <tot><qNFe>'.count($chaves).'</qNFe><vCarga>'.number_format((float)($data['valor_total'] ?? 0), 2, '.', '').'</vCarga><cUnid>01</cUnid><qCarga>'.number_format((float)($data['peso_total'] ?? 0), 4, '.', '').'</qCarga></tot>
                    <infAdic><infCpl>'.htmlspecialchars($data['observacoes'] ?? '', ENT_XML1).'</infCpl></infAdic>
                </infMDFe>
            </MDFe>';

            // Modal Rodoviário (Acoplamento Manual conforme Schema)
            $xml_rodo = '<infModal versaoModal="3.00"><rodo xmlns="http://www.portalfiscal.inf.br/mdfe"><veicTracao><cInt>'.$veiculo['id'].'</cInt><placa>'.preg_replace('/\W/', '', $veiculo['placa']).'</placa><tara>'.(int)$veiculo['tara_kg'].'</tara><capKG>'.(int)$veiculo['capacidade_kg'].'</capKG><tpRod>01</tpRod><tpCar>00</tpCar><UF>'.$fiscal['estado'].'</UF></veicTracao><condutor><xNome>'.htmlspecialchars($mot_nome, ENT_XML1).'</xNome><CPF>'.$mot_cpf.'</CPF></condutor></rodo></infModal>';
            $xml = str_replace('</infMDFe>', "$xml_rodo</infMDFe>", $xml);

            // 5. Assinatura e Transmissão
            $signer = new SefazSigner(__DIR__ . '/../' . $fiscal['certificado_pfx_path'], $fiscal['certificado_senha']);
            $xml_assinado = $signer->signXML($xml, 'infMDFe');

            $transmitter = new SefazTransmitter(__DIR__ . '/../' . $fiscal['certificado_pfx_path'], $fiscal['certificado_senha'], $uf_cod, '2'); // Ambiente Homologação
            $retorno = $transmitter->sendAutorizacao($xml_assinado, 'MDFe');

            if ($retorno['sucesso']) {
                $xml_path = 'storage/xml/'.$chave.'.xml';
                file_put_contents(__DIR__.'/../'.$xml_path, $retorno['xml_retorno']);

                $sql = "INSERT INTO mdfe (empresa_id, veiculo_id, numero_mdfe, uf_origem, uf_destino, motorista_cpf, motorista_nome, status, chave_acesso, protocolo, xml_path, data_emissao) VALUES (?, ?, ?, ?, ?, ?, ?, 'autorizada', ?, ?, ?, NOW())";
                $conn->prepare($sql)->execute([$sessao_empresa_id, $veiculo_id, $nMDF, $uf_origem, $uf_destino, $mot_cpf, $mot_nome, $chave, $retorno['nProt'], $xml_path]);
                
                $conn->commit();
                echo json_encode(['status' => 'success', 'numero' => $nMDF]);
            } else {
                throw new Exception("Rejeição SEFAZ: " . $retorno['xMotivo']);
            }
            exit();
        }
    } catch (Throwable $e) { // Captura Exceptions e Fatal Errors
        if ($conn->inTransaction()) $conn->rollBack();
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        exit();
    }
}

// ==========================================
// PREPARAÇÃO DE DADOS PARA A VIEW (GET)
// ==========================================
$lista_veiculos = [];
$lista_ultimos = [];

try {
    $veiculos = $conn->prepare("SELECT id, placa, tipo_veiculo FROM veiculos WHERE empresa_id = ? AND status = 'ativo' ORDER BY placa ASC");
    $veiculos->execute([$sessao_empresa_id]);
    $lista_veiculos = $veiculos->fetchAll(PDO::FETCH_ASSOC);

    $ultimos = $conn->prepare("SELECT * FROM mdfe WHERE empresa_id = ? ORDER BY id DESC LIMIT 10");
    $ultimos->execute([$sessao_empresa_id]);
    $lista_ultimos = $ultimos->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $erro_banco = "Erro ao carregar dados do banco: " . $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Emissão de MDF-e | CPXB ERP</title>
    <!-- O CSS global cuidará do Header e Sidebar preservando as cores -->
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <style>
        * { box-sizing: border-box; }

        /* TRAVA DE SCROLL HORIZONTAL ISOLADA */
        html, body {
            max-width: 100vw;
            overflow-x: hidden;
            margin: 0;
            padding: 0;
        }

        /* ==========================================
           HEADER NATIVO S/ OVERRIDES GLOBAIS
           ========================================== */
        .top-bar { padding: 10px 20px; display: flex; align-items: center; border-bottom: 2px solid var(--border-color, #eee); background: #000000; }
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

        /* ARQUITETURA DO GRID DO MDF-e */
        .grid-mdfe { 
            display: grid; 
            grid-template-columns: minmax(0, 1fr) 400px; 
            gap: 20px; 
            align-items: start; 
            width: 100%;
        }

        .grid-mdfe > div, .grid-mdfe > aside { min-width: 0; max-width: 100%; }

        /* PAINÉIS E FORMULÁRIOS */
        .form-panel { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); border-top: 4px solid var(--cpxb-blue, #1565c0); width: 100%; }
        .form-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; }
        
        .form-group { display: flex; flex-direction: column; min-width: 0; margin-bottom: 15px; }
        .form-group.span-2 { grid-column: span 2; }
        .form-group.span-4 { grid-column: span 4; }
        .form-group label { font-weight: bold; margin-bottom: 5px; font-size: 0.85rem; color: #333; }
        
        .form-control { padding: 10px; border: 1px solid #ccc; border-radius: 4px; font-size: 1rem; width: 100%; max-width: 100%; transition: 0.3s; background: #fff; }
        .form-control:focus { border-color: var(--cpxb-blue, #1565c0); outline: none; box-shadow: 0 0 5px rgba(21, 101, 192, 0.2); }
        .form-control[type="number"] { font-family: monospace; font-size: 1.1rem; }
        .uppercase { text-transform: uppercase; }
        
        .section-title { font-size: 1.1rem; color: var(--cpxb-blue, #1565c0); border-bottom: 1px solid #eee; padding-bottom: 5px; margin-bottom: 15px; font-weight: bold; text-transform: uppercase; }
        
        /* CARD LATERAL (RESUMO E TRANSMISSÃO) */
        .summary-card { background: #fff; border-radius: 8px; border-top: 5px solid var(--cpxb-pink, #d81b60); padding: 25px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); }
        
        .btn-action { background: var(--cpxb-blue, #1565c0); color: #fff; padding: 15px 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; font-size: 1rem; text-transform: uppercase; transition: 0.3s; width: 100%; text-align: center; }
        .btn-action:hover { background: var(--cpxb-black, #111); }
        .btn-action:disabled { background: #9e9e9e; cursor: not-allowed; }
        .btn-action-auto { width: auto; padding: 10px 20px; }

        /* TABELA RESPONSIVA */
        .table-responsive { width: 100%; overflow-x: auto; background: #fff; border: 1px solid var(--border-color, #eee); border-radius: 6px; }
        .data-table { width: 100%; min-width: 600px; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 12px 15px; border-bottom: 1px solid var(--border-color, #eee); text-align: left; font-size: 0.9rem; }
        .data-table th { background: var(--bg-light, #f4f6f8); color: #333; font-weight: bold; text-transform: uppercase; font-size: 0.8rem; }
        .data-table tr:hover { background: #fdfdfd; }

        /* RESPONSIVIDADE */
        @media (max-width: 1024px) { 
            .grid-mdfe { grid-template-columns: 1fr; } 
        }
        @media (max-width: 768px) {
            .form-grid { grid-template-columns: 1fr; }
            .form-group.span-2, .form-group.span-4 { grid-column: 1 / -1; }
            .form-panel, .summary-card { padding: 15px; }
            .btn-action-auto { width: 100%; margin-top: 10px; }
        }
    </style>
</head>
<body>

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
                        <h2>Emissão de Manifesto (MDF-e 58)</h2>
                        <p>Agrupamento de documentos para transporte interestadual e intermunicipal via ICP-Brasil.</p>
                    </div>
                </div>

                <?php if (isset($erro_banco)): ?>
                    <div style="background: #ffebee; color: #c62828; padding: 15px; border-radius: 6px; margin-bottom: 20px; font-weight: bold; border-left: 5px solid #c62828;">
                        <?php echo htmlspecialchars($erro_banco); ?>
                    </div>
                <?php endif; ?>

                <div class="grid-mdfe">
                    
                    <!-- ESQUERDA: DADOS DO MANIFESTO E DOCUMENTOS -->
                    <div class="form-panel" style="margin-bottom: 0;">
                        
                        <div class="section-title" style="margin-top:0;">1. Rota e Veículo</div>
                        <div class="form-grid">
                            <div class="form-group span-2">
                                <label>UF Origem *</label>
                                <input type="text" id="uf_ini" class="form-control uppercase" maxlength="2" placeholder="Ex: ES">
                            </div>
                            <div class="form-group span-2">
                                <label>UF Destino *</label>
                                <input type="text" id="uf_fim" class="form-control uppercase" maxlength="2" placeholder="Ex: MG">
                            </div>
                            <div class="form-group span-4">
                                <label>Veículo de Tração *</label>
                                <select id="veiculo_id" class="form-control">
                                    <option value="">Selecione o Veículo na base...</option>
                                    <?php foreach($lista_veiculos as $v): ?>
                                        <option value="<?php echo $v['id']; ?>"><?php echo htmlspecialchars($v['placa'] . " (" . $v['tipo_veiculo'] . ")"); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group span-2">
                                <label>Nome do Condutor *</label>
                                <input type="text" id="mot_nome" class="form-control uppercase" oninput="window.forcarMaiuscula(this)">
                            </div>
                            <div class="form-group span-2">
                                <label>CPF do Condutor *</label>
                                <input type="text" id="mot_cpf" class="form-control" oninput="window.mascaraCpfCnpj(this)">
                            </div>
                        </div>

                        <div class="section-title" style="margin-top:25px;">2. Documentos Fiscais Vinculados (NF-e / CT-e)</div>
                        <div style="display: flex; gap: 10px; margin-bottom: 20px; flex-wrap: wrap;">
                            <select id="tipo_doc" class="form-control" style="width: 120px;">
                                <option value="NFe">NF-e</option>
                                <option value="CTe">CT-e</option>
                            </select>
                            <input type="text" id="chave_doc" class="form-control" placeholder="Cole a Chave de Acesso (44 dígitos)" maxlength="44" style="flex: 1; min-width: 200px; font-family: monospace;">
                            <button class="btn-action btn-action-auto" onclick="adicionarChave()">VINCULAR</button>
                        </div>

                        <div class="table-responsive">
                            <table class="data-table" id="tabelaChaves">
                                <thead>
                                    <tr>
                                        <th style="width: 80px;">Tipo</th>
                                        <th>Chave de Acesso Vinculada</th>
                                        <th style="width: 80px; text-align: center;">Ação</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr><td colspan="3" style="text-align:center; padding:20px; color:#999;">Nenhum documento vinculado até o momento.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- DIREITA: RESUMO E TRANSMISSÃO -->
                    <aside>
                        <div class="summary-card">
                            <div class="section-title" style="margin-top:0;">Resumo da Carga Global</div>
                            
                            <div class="form-group" style="margin-bottom: 20px;">
                                <label>VALOR TOTAL DA CARGA (R$) *</label>
                                <input type="number" id="v_total" class="form-control" step="0.01" value="0.00" style="font-size: 1.2rem; color: var(--cpxb-blue);">
                            </div>
                            
                            <div class="form-group" style="margin-bottom: 20px;">
                                <label>PESO BRUTO TOTAL (KG) *</label>
                                <input type="number" id="p_total" class="form-control" step="0.001" value="0.000" style="font-size: 1.2rem;">
                            </div>
                            
                            <div class="form-group" style="margin-bottom: 20px;">
                                <label>OBSERVAÇÕES (Opcional)</label>
                                <textarea id="obs" class="form-control uppercase" rows="4" placeholder="Informações adicionais de interesse do fisco..."></textarea>
                            </div>
                            
                            <button class="btn-action" id="btnEmitir" style="margin-top: 15px;" onclick="emitirMdfe()">
                                ASSINAR E TRANSMITIR MDF-e
                            </button>
                            <p style="font-size: 0.75rem; color: #999; text-align: center; margin-top: 15px; line-height: 1.4;">
                                Comunicação SEFAZ via Web Service<br>Assinatura Padrão ICP-Brasil
                            </p>
                        </div>
                    </aside>

                </div>
            </div> <!-- FIM DO WRAPPER -->
            
        </main>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        // Utilitários Injetados caso app.js não possua
        if (typeof window.forcarMaiuscula !== 'function') {
            window.forcarMaiuscula = function(input) { input.value = input.value.toUpperCase(); };
        }
        if (typeof window.mascaraCpfCnpj !== 'function') {
            window.mascaraCpfCnpj = function(input) { 
                let v = input.value.replace(/\D/g,"");
                if(v.length <= 11){
                    v = v.replace(/(\d{3})(\d)/,"$1.$2");
                    v = v.replace(/(\d{3})(\d)/,"$1.$2");
                    v = v.replace(/(\d{3})(\d{1,2})$/,"$1-$2");
                } else {
                    v = v.replace(/^(\d{2})(\d)/,"$1.$2");
                    v = v.replace(/^(\d{2})\.(\d{3})(\d)/,"$1.$2.$3");
                    v = v.replace(/\.(\d{3})(\d)/,".$1/$2");
                    v = v.replace(/(\d{4})(\d)/,"$1-$2");
                }
                input.value = v;
            };
        }

        let chavesVinculadas = [];

        function adicionarChave() {
            const input = document.getElementById('chave_doc');
            const tipo = document.getElementById('tipo_doc').value;
            const chave = input.value.replace(/\D/g, '');
            
            if (chave.length !== 44) {
                return alert("⚠️ A Chave de Acesso deve conter exatamente 44 dígitos.");
            }
            
            // Verifica duplicidade
            const existe = chavesVinculadas.find(c => c.chave === chave);
            if (existe) {
                return alert("⚠️ Esta chave já foi vinculada a este manifesto.");
            }
            
            chavesVinculadas.push({ tipo: tipo, chave: chave });
            input.value = '';
            renderChaves();
        }

        function removerChave(idx) {
            chavesVinculadas.splice(idx, 1);
            renderChaves();
        }

        function renderChaves() {
            const tbody = document.querySelector('#tabelaChaves tbody');
            tbody.innerHTML = '';
            
            if (chavesVinculadas.length === 0) {
                tbody.innerHTML = '<tr><td colspan="3" style="text-align:center; padding:20px; color:#999;">Nenhum documento vinculado até o momento.</td></tr>';
                return;
            }
            
            chavesVinculadas.forEach((c, i) => {
                const corTipo = c.tipo === 'NFe' ? '#1565c0' : '#d81b60';
                tbody.innerHTML += `
                    <tr>
                        <td><span style="background:${corTipo}; color:#fff; padding:3px 8px; border-radius:4px; font-weight:bold; font-size:0.8rem;">${c.tipo}</span></td>
                        <td style="font-family:monospace; color: #444; font-size: 0.95rem;">${c.chave}</td>
                        <td style="text-align:center;">
                            <button type="button" onclick="removerChave(${i})" style="color:#c62828; border:none; background:none; cursor:pointer; font-weight:900; font-size:1.1rem;" title="Remover chave">✖</button>
                        </td>
                    </tr>`;
            });
        }

        async function emitirMdfe() {
            if (!chavesVinculadas.length) return alert("⚠️ Vincule ao menos um documento (NF-e ou CT-e) à carga.");
            
            const uf_origem = document.getElementById('uf_ini').value;
            const uf_destino = document.getElementById('uf_fim').value;
            const veiculo_id = document.getElementById('veiculo_id').value;
            const mot_cpf = document.getElementById('mot_cpf').value.replace(/\D/g, '');
            const mot_nome = document.getElementById('mot_nome').value;

            if (!uf_origem || !uf_destino || !veiculo_id || !mot_cpf || !mot_nome) {
                return alert("⚠️ Preencha todos os campos obrigatórios da Rota e do Veículo/Condutor.");
            }
            
            const btn = document.getElementById('btnEmitir');
            const rotuloOriginal = btn.innerText;
            btn.disabled = true; 
            btn.innerText = "ASSINANDO NA SEFAZ...";
            btn.style.background = "#e65100"; // Laranja processando

            const payload = {
                acao: 'salvar_mdfe',
                uf_origem: uf_origem,
                uf_destino: uf_destino,
                veiculo_id: veiculo_id,
                motorista_cpf: mot_cpf,
                motorista_nome: mot_nome,
                valor_total: document.getElementById('v_total').value,
                peso_total: document.getElementById('p_total').value,
                observacoes: document.getElementById('obs').value,
                chaves_documentos: chavesVinculadas
            };

            try {
                const res = await fetch('emissao_mdfe.php', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify(payload)
                });
                
                const data = await res.json();
                
                if (data.status === 'success') {
                    alert("✅ MDF-e #" + data.numero + " Autorizado com Sucesso pela SEFAZ!");
                    window.location.reload();
                } else {
                    alert("❌ Rejeição SEFAZ: " + data.message);
                    btn.disabled = false; 
                    btn.innerText = rotuloOriginal;
                    btn.style.background = "";
                }
            } catch(e) { 
                alert("❌ Falha crítica na comunicação com o Web Service da SEFAZ ou erro interno de rede."); 
                btn.disabled = false; 
                btn.innerText = "TENTAR NOVAMENTE";
                btn.style.background = "";
            }
        }
    </script>
</body>
</html>