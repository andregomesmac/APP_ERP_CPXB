// Arquivo: /assets/js/app.js

document.addEventListener("DOMContentLoaded", () => {
    // ==========================================
    // LÓGICA DO MENU HAMBÚRGUER (SIDEBAR)
    // ==========================================
    const menuToggle = document.getElementById('menu-toggle');
    const sidebar = document.getElementById('sidebar');
    
    if (menuToggle && sidebar) {
        menuToggle.addEventListener('click', (e) => {
            e.stopPropagation(); // Evita que o clique feche imediatamente o menu
            sidebar.classList.toggle('active');
        });
        
        document.addEventListener('click', (event) => {
            if (!sidebar.contains(event.target) && sidebar.classList.contains('active')) {
                sidebar.classList.remove('active');
            }
        });
    }

    // ==========================================
    // AUTO-BINDING DE CAIXA ALTA/BAIXA (Fallback Global)
    // ==========================================
    // Aplica formatação automática em inputs que não possuam a chamada 'oninput' direta
    document.querySelectorAll('input[type="text"]:not(.lowercase):not([oninput])').forEach(input => {
        input.addEventListener('input', function() { window.forcarMaiuscula(this); });
    });
    
    document.querySelectorAll('input[type="email"], .lowercase').forEach(input => {
        input.addEventListener('input', function() { window.forcarMinuscula(this); });
    });
});

// ==========================================
// FUNÇÕES GLOBAIS DE HIGIENIZAÇÃO (Preservando Cursor)
// ==========================================
window.forcarMaiuscula = function(input) {
    if (document.activeElement === input && typeof input.selectionStart === 'number') {
        let start = input.selectionStart;
        let end = input.selectionEnd;
        input.value = input.value.toUpperCase();
        input.setSelectionRange(start, end);
    } else {
        input.value = input.value.toUpperCase();
    }
};

window.forcarMinuscula = function(input) {
    if (document.activeElement === input && typeof input.selectionStart === 'number') {
        let start = input.selectionStart;
        let end = input.selectionEnd;
        input.value = input.value.toLowerCase();
        input.setSelectionRange(start, end);
    } else {
        input.value = input.value.toLowerCase();
    }
};

// ==========================================
// MÁSCARAS GLOBAIS DE ENTRADA
// ==========================================
window.mascaraCpfCnpj = function(i) {
    let v = i.value.replace(/\D/g, "");
    if (v.length <= 11) {
        v = v.replace(/(\d{3})(\d)/, "$1.$2");
        v = v.replace(/(\d{3})(\d)/, "$1.$2");
        v = v.replace(/(\d{3})(\d{1,2})$/, "$1-$2");
    } else {
        v = v.replace(/^(\d{2})(\d)/, "$1.$2");
        v = v.replace(/^(\d{2})\.(\d{3})(\d)/, "$1.$2.$3");
        v = v.replace(/\.(\d{3})(\d)/, ".$1/$2");
        v = v.replace(/(\d{4})(\d)/, "$1-$2");
    }
    i.value = v.substring(0, 18);
};

window.mascaraCEP = function(i) {
    let v = i.value.replace(/\D/g, "");
    v = v.replace(/^(\d{5})(\d)/, "$1-$2");
    i.value = v.substring(0, 9);
};

window.mascaraTelefone = function(i) {
    let v = i.value.replace(/\D/g, "");
    v = v.replace(/^(\d{2})(\d)/g, "($1) $2");
    v = v.replace(/(\d)(\d{4})$/, "$1-$2");
    i.value = v.substring(0, 15);
};

window.mascaraLC116 = function(i) {
    let v = i.value.replace(/\D/g, "");
    if (v.length > 2) {
        v = v.replace(/^(\d{2})(\d)/, "$1.$2");
    }
    i.value = v.substring(0, 5);
};

// Função utilitária para acionar máscaras programaticamente na edição de registros
window.dispararMascara = function(el_id, func_mascara) {
    let el = document.getElementById(el_id);
    if (el && el.value) {
        func_mascara(el);
    }
};

// ==========================================
// VALIDAÇÕES MATEMÁTICAS
// ==========================================
window.validarCPF = function(cpf) {
    cpf = cpf.replace(/\D/g, '');
    if (cpf.length !== 11 || /^(\d)\1{10}$/.test(cpf)) return false;
    let soma = 0, resto;
    for (let i = 1; i <= 9; i++) soma += parseInt(cpf.substring(i-1, i)) * (11 - i);
    resto = (soma * 10) % 11;
    if ((resto === 10) || (resto === 11)) resto = 0;
    if (resto !== parseInt(cpf.substring(9, 10))) return false;
    soma = 0;
    for (let i = 1; i <= 10; i++) soma += parseInt(cpf.substring(i-1, i)) * (12 - i);
    resto = (soma * 10) % 11;
    if ((resto === 10) || (resto === 11)) resto = 0;
    if (resto !== parseInt(cpf.substring(10, 11))) return false;
    return true;
};