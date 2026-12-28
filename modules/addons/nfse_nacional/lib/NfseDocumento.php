<?php
if (!defined("WHMCS")) { die("This file cannot be accessed directly"); }

/**
 * CPF e CNPJ, inclusive o CNPJ alfanumerico (12 posicoes 0-9A-Z + 2 digitos verificadores).
 */
class NfseDocumento
{
    /** Remove pontuacao e deixa em maiusculas. Nao descarta letras. */
    public static function normalizar(string $doc): string
    {
        return preg_replace('/[^0-9A-Z]/', '', strtoupper($doc));
    }

    /**
     * Identifica o documento digitado no cadastro. Confere o DV do CNPJ.
     * Aceita antes do numero so os rotulos Documento, CPF, CNPJ, CPF/CNPJ e "CPF ou CNPJ", seguidos de espaco ou
     * dois-pontos. Outras letras fazem parte do documento. Depois do rotulo CNPJ, 11 digitos nao viram CPF.
     *
     * @return array{tipo:string,valor:string} tipo: cpf, cnpj ou invalido
     */
    public static function identificar(string $doc): array
    {
        $rotulo = '';
        $padrao = '/^\s*(?:DOCUMENTO(?:\s*:|\s)\s*)?'
            . '(?:(CPF(?:\s*\/\s*|\s+OU\s+)CNPJ|CNPJ(?:\s*\/\s*|\s+OU\s+)CPF|CPF|CNPJ)(?:\s*N[º°]\.?)?(?:\s*:|\s)\s*)?/iu';
        if (preg_match($padrao, $doc, $m)) {
            $rotulo = strtoupper($m[1] ?? '');
            $doc    = substr($doc, strlen($m[0]));
        }
        $valor = self::normalizar($doc);

        if ($rotulo !== 'CNPJ' && preg_match('/^\d{11}$/', $valor)) {
            return array('tipo' => 'cpf', 'valor' => $valor);
        }
        if (self::cnpjValido($valor)) {
            return array('tipo' => 'cnpj', 'valor' => $valor);
        }
        return array('tipo' => 'invalido', 'valor' => '');
    }

    /** Modulo 11 com o valor de cada caractere = codigo ASCII - 48. */
    public static function cnpjValido(string $cnpj): bool
    {
        if (!preg_match('/^[0-9A-Z]{12}\d{2}$/D', $cnpj)) {
            return false;
        }
        foreach (array(12, 13) as $tamanho) {
            $soma = 0;
            for ($i = 0; $i < $tamanho; $i++) {
                $soma += (ord($cnpj[$i]) - 48) * (($tamanho - 1 - $i) % 8 + 2);
            }
            $resto = $soma % 11;
            if ((int)$cnpj[$tamanho] !== ($resto < 2 ? 0 : 11 - $resto)) {
                return false;
            }
        }
        return true;
    }

    /** Aplica a pontuacao de CPF ou CNPJ; outros documentos voltam como vieram. */
    public static function formatar(string $doc): string
    {
        $limpo = self::normalizar($doc);
        if (preg_match('/^[0-9A-Z]{12}\d{2}$/', $limpo)) {
            return preg_replace('/^(.{2})(.{3})(.{3})(.{4})(.{2})$/', '$1.$2.$3/$4-$5', $limpo);
        }
        if (preg_match('/^\d{11}$/', $limpo)) {
            return preg_replace('/^(.{3})(.{3})(.{3})(.{2})$/', '$1.$2.$3-$4', $limpo);
        }
        return $doc;
    }
}
