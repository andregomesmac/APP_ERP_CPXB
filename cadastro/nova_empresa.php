<?php
/**
 * CPXB ERP - Landing Page Profissional
 * Desenvolvido por CPXB Soluções - 100% Capixaba
 */

error_reporting(0);
ini_set('display_errors', 0);

require_once '../config/config.php';

if (!defined('BASE_URL')) {
    // Fallback caso acesse direto para testes visuais fora do ambiente
    define('BASE_URL', '');
}

$plano_id = isset($_GET['plano']) ? (int)$_GET['plano'] : 1;
$erro = isset($_GET['erro']) ? $_GET['erro'] : null;
$msg_erro = isset($_GET['msg']) ? urldecode($_GET['msg']) : "Erro ao processar o cadastro.";

// Controle de UI baseado na escolha de Planos (Atualizado para 3 planos)
switch ($plano_id) {
    case 2:
        $nome_plano = 'Premium (R$ 197/mês)';
        $is_trial = false;
        $txt_botao = 'Cadastrar e Ir para Pagamento';
        break;
    case 3:
        $nome_plano = 'Essencial (R$ 157/mês)';
        $is_trial = false;
        $txt_botao = 'Cadastrar e Ir para Pagamento';
        break;
    case 1:
    default:
        $plano_id = 1; // Garante que qualquer outro ID caia no Starter
        $nome_plano = 'Starter (R$ 97/mês)';
        $is_trial = true;
        $txt_botao = 'Finalizar Cadastro e Acessar o ERP';
        break;
}

// Pega apenas a primeira palavra (o nome do plano) para a badge de aviso
$nome_plano_curto = explode(' ', $nome_plano)[0];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cadastro de Empresa | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <style>
        * { box-sizing: border-box; }
        body { background-color: #f4f7f6; font-family: sans-serif; margin: 0; padding: 0; }
        
        .container { padding: 0 20px; width: 100%; max-width: 100vw; }
        .signup-container { max-width: 800px; margin: 40px auto; background: var(--cpxb-white, #fff); padding: 40px; border-radius: 8px; box-shadow: 0 10px 25px rgba(0,0,0,0.1); border-top: 5px solid var(--cpxb-blue, #1565c0); width: 100%; }
        
        .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        .form-group { margin-bottom: 15px; position: relative; width: 100%; }
        .form-group.full-width { grid-column: span 2; }
        .form-group label { display: block; margin-bottom: 5px; font-weight: 600; color: var(--cpxb-black, #212121); font-size: 0.95rem; }
        
        .form-control { width: 100%; padding: 12px; border: 1px solid var(--border-color, #ddd); border-radius: 4px; font-size: 1rem; transition: 0.3s; }
        .form-control:focus { border-color: var(--cpxb-blue, #1565c0); outline: none; box-shadow: 0 0 5px rgba(21, 101, 192, 0.2); }
        .uppercase { text-transform: uppercase; }
        .lowercase { text-transform: lowercase; }
        
        .section-title-form { grid-column: span 2; font-size: 1.2rem; color: var(--cpxb-blue, #1565c0); margin-top: 20px; border-bottom: 2px solid var(--bg-light, #f9f9f9); padding-bottom: 5px; font-weight: bold; }
        .btn-submit { background-color: var(--cpxb-pink, #d81b60); color: var(--cpxb-white, #fff); border: none; padding: 15px; font-size: 1.2rem; font-weight: bold; border-radius: 4px; cursor: pointer; width: 100%; margin-top: 20px; transition: background 0.3s; text-transform: uppercase; }
        .btn-submit:hover { background-color: var(--cpxb-black, #212121); }
        .btn-submit:disabled { background-color: #cccccc; color: #666666; cursor: not-allowed; }
        
        .alert-error { background-color: #ffebee; color: #c62828; padding: 15px; border-radius: 4px; margin-bottom: 20px; font-weight: bold; grid-column: span 2; border-left: 5px solid #c62828; }
        .loading-info { font-size: 0.8rem; color: var(--cpxb-blue, #1565c0); display: none; margin-top: 5px; font-weight: bold; }
        
        .trial-badge { display: inline-block; background-color: #e8f5e9; color: #2e7d32; padding: 8px 18px; border-radius: 30px; font-size: 0.9rem; font-weight: 700; border: 1px solid #c8e6c9; margin-top: 5px; box-shadow: 0 2px 5px rgba(46, 125, 50, 0.1); }
        .premium-badge { display: inline-block; background-color: #fff3e0; color: #e65100; padding: 8px 18px; border-radius: 30px; font-size: 0.9rem; font-weight: 700; border: 1px solid #ffe0b2; margin-top: 5px; box-shadow: 0 2px 5px rgba(230, 81, 0, 0.1); }
        
        #senha_status { font-size: 0.85rem; font-weight: bold; margin-top: 5px; display: block; }

        @media (max-width: 768px) {
            .form-grid { grid-template-columns: 1fr; }
            .form-group.full-width { grid-column: span 1; }
            .section-title-form { grid-column: span 1; }
            .signup-container { padding: 25px 20px; margin: 20px auto; }
            .alert-error { grid-column: span 1; }
            .trial-badge, .premium-badge { font-size: 0.8rem; padding: 6px 12px; }
        }
    </style>
</head>
<body>

    <header class="landing-header" style="background: var(--cpxb-white, #fff); padding: 15px 30px; box-shadow: 0 2px 5px rgba(0,0,0,0.05); display: flex; justify-content: space-between; align-items: center;">
        <div class="landing-brand" style="color: var(--cpxb-blue, #1565c0); font-size: 1.5rem; font-weight: bold;">
            CPXB <span style="color: var(--cpxb-pink, #d81b60);">ERP</span>
        </div>
        <a href="<?php echo BASE_URL; ?>/" style="color: var(--cpxb-blue, #1565c0); text-decoration: none; font-weight: bold;">← Voltar ao Início</a>
    </header>

    <div class="container">
        <div class="signup-container">
            <h2 style="text-align: center; color: var(--cpxb-black, #212121); margin-bottom: 10px;">Crie sua conta no CPXB ERP</h2>
            <p style="text-align: center; color: var(--text-muted, #666); margin-bottom: 5px; font-size: 1.1rem;">
                Plano Selecionado: <strong style="color: var(--cpxb-blue, #1565c0);"><?php echo $nome_plano; ?></strong>
            </p>
            
            <div style="text-align: center; margin-bottom: 30px;">
                <?php if (!$is_trial): ?>
                    <span class="premium-badge">⚠️ O Plano <?php echo $nome_plano_curto; ?> requer pagamento imediato. Sem período de testes.</span>
                <?php else: ?>
                    <span class="trial-badge">✓ Ativando teste gratuito de 7 dias. Nenhum valor será cobrado agora.</span>
                <?php endif; ?>
            </div>

            <form action="processar_empresa.php" method="POST" class="form-grid" id="formCadastro">
                <input type="hidden" name="plano_id" value="<?php echo $plano_id; ?>">

                <?php if ($erro): ?>
                    <div class="alert-error"><?php echo htmlspecialchars($msg_erro); ?></div>
                <?php endif; ?>

                <div class="section-title-form">1. Dados e Contato</div>
                
                <div class="form-group full-width">
                    <label for="cpf_cnpj">CPF/CNPJ * (Digite CNPJ para auto-completar)</label>
                    <input type="text" name="cpf_cnpj" id="cpf_cnpj" class="form-control" required oninput="mascaraCpfCnpj(this)" onblur="buscarDadosCNPJ(this.value)" autofocus>
                    <span class="loading-info" id="cnpjStatus">Consultando Receita Federal...</span>
                </div>
                <div class="form-group full-width">
                    <label for="nome_razao_social">Nome Completo/Razão Social *</label>
                    <input type="text" name="nome_razao_social" id="nome_razao_social" class="form-control uppercase" required maxlength="150" oninput="forcarMaiuscula(this)">
                </div>
                
                <div class="form-group">
                    <label for="rg_ie">RG / Inscrição Estadual *</label>
                    <input type="text" name="rg_ie" id="rg_ie" class="form-control uppercase" required maxlength="50" oninput="forcarMaiuscula(this)">
                </div>
                <div class="form-group">
                    <label for="im">Inscrição Municipal</label>
                    <input type="text" name="im" id="im" class="form-control uppercase" maxlength="50" oninput="forcarMaiuscula(this)">
                </div>

                <div class="form-group">
                    <label for="email_empresa">E-mail Corporativo *</label>
                    <input type="email" name="email_empresa" id="email_empresa" class="form-control lowercase" required maxlength="100" oninput="forcarMinuscula(this)">
                </div>
                <div class="form-group">
                    <label for="telefone">Telefone / WhatsApp *</label>
                    <input type="text" name="telefone" id="telefone" class="form-control" required maxlength="15" oninput="mascaraTelefone(this)">
                </div>

                <div class="section-title-form">2. Endereço Completo</div>

                <div class="form-group">
                    <label for="cep">CEP *</label>
                    <input type="text" name="cep" id="cep" class="form-control" required maxlength="9" oninput="mascaraCEP(this)" onblur="buscarCEP(this.value)">
                    <span class="loading-info" id="cepStatus">Buscando endereço...</span>
                </div>
                <div class="form-group">
                    <label for="estado">Estado (UF) *</label>
                    <input type="text" name="estado" id="estado" class="form-control uppercase" required maxlength="2" oninput="forcarMaiuscula(this)">
                </div>
                <div class="form-group full-width">
                    <label for="rua">Rua / Logradouro *</label>
                    <input type="text" name="rua" id="rua" class="form-control uppercase" required maxlength="150" oninput="forcarMaiuscula(this)">
                </div>
                <div class="form-group">
                    <label for="numero">Número *</label>
                    <input type="text" name="numero" id="numero" class="form-control uppercase" required maxlength="20" oninput="forcarMaiuscula(this)">
                </div>
                <div class="form-group">
                    <label for="complemento">Complemento</label>
                    <input type="text" name="complemento" id="complemento" class="form-control uppercase" maxlength="100" placeholder="Sala, Galpão, Apto..." oninput="forcarMaiuscula(this)">
                </div>
                <div class="form-group">
                    <label for="bairro">Bairro *</label>
                    <input type="text" name="bairro" id="bairro" class="form-control uppercase" required maxlength="100" oninput="forcarMaiuscula(this)">
                </div>
                <div class="form-group">
                    <label for="cidade">Cidade *</label>
                    <input type="text" name="cidade" id="cidade" class="form-control uppercase" required maxlength="100" oninput="forcarMaiuscula(this)">
                </div>

                <div class="section-title-form">3. Administrador do Sistema (Acesso)</div>

                <div class="form-group full-width">
                    <label for="nome_admin">Nome do Gestor *</label>
                    <input type="text" name="nome_admin" id="nome_admin" class="form-control uppercase" required maxlength="100" oninput="forcarMaiuscula(this)">
                </div>
                <div class="form-group">
                    <label for="cpf_admin">CPF do Gestor *</label>
                    <input type="text" name="cpf_admin" id="cpf_admin" class="form-control" required oninput="mascaraCpfCnpj(this)" maxlength="14">
                </div>
                <div class="form-group">
                    <label for="email_admin">E-mail de Login *</label>
                    <input type="email" name="email_admin" id="email_admin" class="form-control lowercase" required maxlength="100" oninput="forcarMinuscula(this)">
                </div>
                
                <div class="form-group">
                    <label for="senha_admin">Crie sua Senha de Acesso *</label>
                    <input type="password" name="senha_admin" id="senha_admin" class="form-control" required minlength="6" placeholder="Mínimo de 6 caracteres" oninput="verificarSenhas()">
                </div>
                <div class="form-group">
                    <label for="senha_admin_confirmacao">Confirme sua Senha *</label>
                    <input type="password" name="senha_admin_confirmacao" id="senha_admin_confirmacao" class="form-control" required minlength="6" placeholder="Repita a senha" oninput="verificarSenhas()">
                    <span id="senha_status"></span>
                </div>

                <div class="form-group full-width">
                    <button type="submit" class="btn-submit" id="btnSubmit"><?php echo $txt_botao; ?></button>
                </div>
            </form>
        </div>
    </div>

    <script>
        // ==========================================
        // VALIDAÇÃO DE SENHAS
        // ==========================================
        function verificarSenhas() {
            const s1 = document.getElementById('senha_admin').value;
            const s2 = document.getElementById('senha_admin_confirmacao').value;
            const status = document.getElementById('senha_status');
            const btn = document.getElementById('btnSubmit');

            if (s2 === '') {
                status.innerText = '';
                btn.disabled = false;
                return;
            }

            if (s1 === s2) {
                status.innerText = '✔ Senhas idênticas';
                status.style.color = '#2e7d32'; 
                btn.disabled = false;
            } else {
                status.innerText = '✖ As senhas não conferem';
                status.style.color = '#c62828'; 
                btn.disabled = true;
            }
        }

        // ==========================================
        // HIGIENIZAÇÃO DE CAIXA E MÁSCARAS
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

        function forcarMinuscula(input) {
            if (document.activeElement === input && typeof input.selectionStart === 'number') {
                let start = input.selectionStart;
                let end = input.selectionEnd;
                input.value = input.value.toLowerCase();
                input.setSelectionRange(start, end);
            } else {
                input.value = input.value.toLowerCase();
            }
        }

        function mascaraCpfCnpj(i) {
            let v = i.value.replace(/\D/g,"");
            if (v.length <= 11) {
                v = v.replace(/(\d{3})(\d)/,"$1.$2");
                v = v.replace(/(\d{3})(\d)/,"$1.$2");
                v = v.replace(/(\d{3})(\d{1,2})$/,"$1-$2");
            } else {
                v = v.replace(/^(\d{2})(\d)/,"$1.$2");
                v = v.replace(/^(\d{2})\.(\d{3})(\d)/,"$1.$2.$3");
                v = v.replace(/\.(\d{3})(\d)/,".$1/$2");
                v = v.replace(/(\d{4})(\d)/,"$1-$2");
            }
            i.value = v;
        }

        function mascaraTelefone(i) {
            let v = i.value.replace(/\D/g,"");
            v = v.replace(/^(\d{2})(\d)/g,"($1) $2");
            v = v.replace(/(\d)(\d{4})$/,"$1-$2");
            i.value = v;
        }

        function mascaraCEP(i) {
            let v = i.value.replace(/\D/g,"");
            v = v.replace(/^(\d{5})(\d)/,"$1-$2");
            i.value = v;
        }

        // ==========================================
        // INTEGRAÇÃO DE APIS (ViaCEP e BrasilAPI)
        // ==========================================
        function buscarCEP(cep) {
            cep = cep.replace(/\D/g, '');
            if (cep.length === 8) {
                document.getElementById('cepStatus').style.display = 'block';
                fetch(`https://viacep.com.br/ws/${cep}/json/`)
                    .then(res => res.json())
                    .then(dados => {
                        document.getElementById('cepStatus').style.display = 'none';
                        if (!("erro" in dados)) {
                            let inputRua = document.getElementById('rua');
                            inputRua.value = dados.logradouro;
                            forcarMaiuscula(inputRua);

                            let inputBairro = document.getElementById('bairro');
                            inputBairro.value = dados.bairro;
                            forcarMaiuscula(inputBairro);

                            let inputCidade = document.getElementById('cidade');
                            inputCidade.value = dados.localidade;
                            forcarMaiuscula(inputCidade);

                            let inputEstado = document.getElementById('estado');
                            inputEstado.value = dados.uf;
                            forcarMaiuscula(inputEstado);

                            document.getElementById('numero').focus();
                        }
                    })
                    .catch(() => document.getElementById('cepStatus').style.display = 'none');
            }
        }

        function buscarDadosCNPJ(cnpj) {
            cnpj = cnpj.replace(/\D/g, '');
            if (cnpj.length === 14) {
                document.getElementById('cnpjStatus').style.display = 'block';
                fetch(`https://brasilapi.com.br/api/cnpj/v1/${cnpj}`)
                    .then(res => res.json())
                    .then(dados => {
                        document.getElementById('cnpjStatus').style.display = 'none';
                        if (dados.razao_social) {
                            let inputRazao = document.getElementById('nome_razao_social');
                            inputRazao.value = dados.razao_social;
                            forcarMaiuscula(inputRazao);

                            if(dados.email) {
                                let inputEmail = document.getElementById('email_empresa');
                                inputEmail.value = dados.email;
                                forcarMinuscula(inputEmail);
                            }
                            
                            if(dados.cep) {
                                document.getElementById('cep').value = dados.cep;
                                document.getElementById('cep').dispatchEvent(new Event('input'));
                                buscarCEP(dados.cep);
                            }
                            
                            if(dados.ddd_telefone_1) {
                                let inputTel = document.getElementById('telefone');
                                inputTel.value = dados.ddd_telefone_1;
                                inputTel.dispatchEvent(new Event('input')); 
                            }
                        }
                    })
                    .catch(() => document.getElementById('cnpjStatus').style.display = 'none');
            }
        }

        document.getElementById('formCadastro').addEventListener('submit', function(e) {
            if(document.getElementById('senha_admin').value !== document.getElementById('senha_admin_confirmacao').value) {
                e.preventDefault();
                alert("As senhas não conferem. Verifique e tente novamente.");
            }
        });
    </script>
</body>
</html>