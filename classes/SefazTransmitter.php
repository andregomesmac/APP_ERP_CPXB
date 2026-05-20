<?php
// Arquivo: /classes/SefazTransmitter.php

class SefazTransmitter {
    private $cert_path;
    private $decrypted_pass;
    private $uf_ibge;
    private $ambiente; // 1=Producao, 2=Homologacao

    public function __construct($cert_path, $encrypted_password, $uf_ibge = '32', $ambiente = '2') {
        $this->cert_path = __DIR__ . '/../' . $cert_path;
        $crypt_key = hash('sha256', 'CPXB_ERP_SECURE_KEY_2026', true);
        $crypt_iv = substr(hash('sha256', 'CPXB_ERP_IV_2026', true), 0, 16);
        $this->decrypted_pass = openssl_decrypt($encrypted_password, 'aes-256-cbc', $crypt_key, 0, $crypt_iv);
        $this->uf_ibge = $uf_ibge;
        $this->ambiente = $ambiente;
    }

    private function createTempPem() {
        if (!file_exists($this->cert_path)) {
            throw new Exception("Certificado PFX não encontrado: " . $this->cert_path);
        }
        
        $pfx_content = file_get_contents($this->cert_path);
        $certs = [];
        if (!openssl_pkcs12_read($pfx_content, $certs, $this->decrypted_pass)) {
            throw new Exception("Falha ao ler o certificado. Senha inválida ou arquivo corrompido.");
        }

        $pem_content = $certs['cert'] . "\n" . $certs['pkey'];
        $tmp_file = tempnam(sys_get_temp_dir(), 'sefaz_cert_');
        file_put_contents($tmp_file, $pem_content);
        
        return $tmp_file;
    }

    /**
     * @param string $xml_assinado O XML já com a tag <Signature>
     * @param string $tipoDoc 'NFe', 'NFCe', 'CTe', 'MDFe'
     */
    public function sendAutorizacao($xml_assinado, $tipoDoc = 'NFe') {
        $pem_file = $this->createTempPem();

        try {
            // Roteamento de Endpoints (SVRS - Sefaz Virtual do Rio Grande do Sul)
            $url = '';
            $soap_action = '';
            $soap_envelope = '';
            $namespace = '';

            // Limpeza blindada via Regex para remover a declaração <?xml ... ?> independente de aspas
            $xml_limpo = trim(preg_replace('/<\?xml.*?\?>/i', '', $xml_assinado));

            if ($tipoDoc === 'NFe') {
                $url = ($this->ambiente == '2') ? 'https://nfe-homologacao.svrs.rs.gov.br/ws/NfeAutorizacao/NFeAutorizacao4.asmx' : 'https://nfe.svrs.rs.gov.br/ws/NfeAutorizacao/NFeAutorizacao4.asmx';
                $namespace = 'http://www.portalfiscal.inf.br/nfe/wsdl/NFeAutorizacao4';
                $soap_action = $namespace . '/nfeAutorizacaoLote';
                $soap_envelope = $this->buildSoapEnvelopeNFe($xml_limpo, $namespace);
            } 
            elseif ($tipoDoc === 'NFCe') {
                $url = ($this->ambiente == '2') ? 'https://nfce-homologacao.svrs.rs.gov.br/ws/NfeAutorizacao/NFeAutorizacao4.asmx' : 'https://nfce.svrs.rs.gov.br/ws/NfeAutorizacao/NFeAutorizacao4.asmx';
                $namespace = 'http://www.portalfiscal.inf.br/nfe/wsdl/NFeAutorizacao4';
                $soap_action = $namespace . '/nfeAutorizacaoLote';
                $soap_envelope = $this->buildSoapEnvelopeNFe($xml_limpo, $namespace);
            }
            elseif ($tipoDoc === 'CTe') {
                $url = ($this->ambiente == '2') ? 'https://cte-homologacao.svrs.rs.gov.br/ws/cterecepcaov4/CTeRecepcaoV4.asmx' : 'https://cte.svrs.rs.gov.br/ws/cterecepcaov4/CTeRecepcaoV4.asmx';
                $namespace = 'http://www.portalfiscal.inf.br/cte/wsdl/CTeRecepcaoV4';
                $soap_action = $namespace . '/cteRecepcaoLote';
                $soap_envelope = $this->buildSoapEnvelopeCTe($xml_limpo, $namespace);
            }
            elseif ($tipoDoc === 'MDFe') {
                $url = ($this->ambiente == '2') ? 'https://mdfe-homologacao.svrs.rs.gov.br/ws/MDFeRecepcao/MDFeRecepcao.asmx' : 'https://mdfe.svrs.rs.gov.br/ws/MDFeRecepcao/MDFeRecepcao.asmx';
                $namespace = 'http://www.portalfiscal.inf.br/mdfe/wsdl/MDFeRecepcao';
                $soap_action = $namespace . '/mdfeRecepcaoLote';
                $soap_envelope = $this->buildSoapEnvelopeMDFe($xml_limpo, $namespace);
            } else {
                throw new Exception("Tipo de documento fiscal desconhecido: " . $tipoDoc);
            }

            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $soap_envelope);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Content-Type: application/soap+xml; charset=utf-8; action="'.$soap_action.'"',
                'Content-Length: ' . strlen($soap_envelope)
            ]);
            
            // Timeout preventivo
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            
            // Autenticação mTLS
            curl_setopt($ch, CURLOPT_SSLCERT, $pem_file);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // Em produção, aponte para o bundle da cadeia ICP-Brasil
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);

            $response = curl_exec($ch);
            $error = curl_error($ch);
            curl_close($ch);
            
            if ($error) {
                throw new Exception("Erro cURL Transmissão Sefaz: " . $error);
            }

            return $this->parseSefazResponse($response, $tipoDoc);

        } finally {
            // BLINDAGEM: Garante a exclusão da chave privada temporária ocorra o que ocorrer
            if (file_exists($pem_file)) {
                @unlink($pem_file);
            }
        }
    }

    private function buildSoapEnvelopeNFe($xml_limpo, $ns) {
        return '<?xml version="1.0" encoding="utf-8"?>
        <soap12:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema" xmlns:soap12="http://www.w3.org/2003/05/soap-envelope">
          <soap12:Header>
            <nfeCabecMsg xmlns="'.$ns.'"><cUF>'.$this->uf_ibge.'</cUF><versaoDados>4.00</versaoDados></nfeCabecMsg>
          </soap12:Header>
          <soap12:Body>
            <nfeDadosMsg xmlns="'.$ns.'">
              <enviNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">
                <idLote>'.time().'</idLote><indSinc>1</indSinc>'.$xml_limpo.'
              </enviNFe>
            </nfeDadosMsg>
          </soap12:Body>
        </soap12:Envelope>';
    }

    private function buildSoapEnvelopeCTe($xml_limpo, $ns) {
        return '<?xml version="1.0" encoding="utf-8"?>
        <soap12:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema" xmlns:soap12="http://www.w3.org/2003/05/soap-envelope">
          <soap12:Header>
            <cteCabecMsg xmlns="'.$ns.'"><cUF>'.$this->uf_ibge.'</cUF><versaoDados>4.00</versaoDados></cteCabecMsg>
          </soap12:Header>
          <soap12:Body>
            <cteDadosMsg xmlns="'.$ns.'">
              <enviCTe xmlns="http://www.portalfiscal.inf.br/cte" versao="4.00">
                <idLote>'.time().'</idLote>'.$xml_limpo.'
              </enviCTe>
            </cteDadosMsg>
          </soap12:Body>
        </soap12:Envelope>';
    }

    private function buildSoapEnvelopeMDFe($xml_limpo, $ns) {
        return '<?xml version="1.0" encoding="utf-8"?>
        <soap12:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema" xmlns:soap12="http://www.w3.org/2003/05/soap-envelope">
          <soap12:Header>
            <mdfeCabecMsg xmlns="'.$ns.'"><cUF>'.$this->uf_ibge.'</cUF><versaoDados>3.00</versaoDados></mdfeCabecMsg>
          </soap12:Header>
          <soap12:Body>
            <mdfeDadosMsg xmlns="'.$ns.'">
              <enviMDFe xmlns="http://www.portalfiscal.inf.br/mdfe" versao="3.00">
                <idLote>'.time().'</idLote>'.$xml_limpo.'
              </enviMDFe>
            </mdfeDadosMsg>
          </soap12:Body>
        </soap12:Envelope>';
    }

    private function parseSefazResponse($soap_response, $tipoDoc) {
        $clean_xml = preg_replace('/(<\/?)(\w+):([^>]*>)/', '$1$2$3', $soap_response);
        $xml = @simplexml_load_string($clean_xml);
        
        if (!$xml) {
            throw new Exception("Retorno da Sefaz inválido ou indisponível.");
        }
        
        $cStat = ''; $xMotivo = ''; $nProt = null; $sucesso = false;

        if ($tipoDoc === 'NFe' || $tipoDoc === 'NFCe') {
            $retorno = $xml->soap12Body->nfeResultMsg->retEnviNFe ?? null;
            if ($retorno) {
                $cStat = (string)$retorno->cStat;
                $xMotivo = (string)$retorno->xMotivo;
                if ($cStat == '104' && isset($retorno->protNFe)) {
                    $cStat = (string)$retorno->protNFe->infProt->cStat;
                    $xMotivo = (string)$retorno->protNFe->infProt->xMotivo;
                    $nProt = (string)$retorno->protNFe->infProt->nProt;
                    $sucesso = ($cStat == '100' || $cStat == '150');
                }
            }
        } elseif ($tipoDoc === 'CTe') {
            $retorno = $xml->soap12Body->cteResultMsg->retEnviCTe ?? null;
            if ($retorno) {
                $cStat = (string)$retorno->cStat;
                $xMotivo = (string)$retorno->xMotivo;
                if ($cStat == '104' && isset($retorno->protCTe)) {
                    $cStat = (string)$retorno->protCTe->infProt->cStat;
                    $xMotivo = (string)$retorno->protCTe->infProt->xMotivo;
                    $nProt = (string)$retorno->protCTe->infProt->nProt;
                    $sucesso = ($cStat == '100');
                }
            }
        } elseif ($tipoDoc === 'MDFe') {
            $retorno = $xml->soap12Body->mdfeResultMsg->retEnviMDFe ?? null;
            if ($retorno) {
                $cStat = (string)$retorno->cStat;
                $xMotivo = (string)$retorno->xMotivo;
                if ($cStat == '104' && isset($retorno->protMDFe)) {
                    $cStat = (string)$retorno->protMDFe->infProt->cStat;
                    $xMotivo = (string)$retorno->protMDFe->infProt->xMotivo;
                    $nProt = (string)$retorno->protMDFe->infProt->nProt;
                    $sucesso = ($cStat == '100');
                }
            }
        }

        if ($cStat === '') {
            throw new Exception("Falha ao interpretar o envelope SOAP de resposta da Sefaz.");
        }

        return [
            'sucesso' => $sucesso,
            'cStat' => $cStat,
            'xMotivo' => $xMotivo,
            'nProt' => $nProt,
            'xml_retorno' => $soap_response
        ];
    }
}