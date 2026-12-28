<?php
if (!defined("WHMCS")) { die("This file cannot be accessed directly"); }

/**
 * Municipios do IBGE: codigo por nome/UF (DPS) e nome/UF por codigo (DANFSe).
 */
class NfseMunicipios
{
    private static ?array $tabela = null;

    private static function tabela(): array
    {
        return self::$tabela ??= require __DIR__ . '/municipios_ibge.php';
    }

    /** "Municipio / UF", ou '' se o codigo nao existir. */
    public static function descricao(string $codigo): string
    {
        return implode(' / ', self::tabela()[$codigo] ?? []);
    }

    public static function uf(string $codigo): string
    {
        return self::tabela()[$codigo][1] ?? '';
    }

    public static function codigo(string $nome, string $uf): ?string
    {
        $nome = self::normalizar($nome);
        $uf   = strtoupper(trim($uf));
        foreach (self::tabela() as $codigo => $municipio) {
            if ($municipio[1] === $uf && self::normalizar($municipio[0]) === $nome) {
                return (string)$codigo;
            }
        }
        return null;
    }

    /** Minusculas, sem acento nem apostrofo; hifen vale como espaco. */
    private static function normalizar(string $nome): string
    {
        $nome = strtr($nome, [
            'á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','Á'=>'a','À'=>'a','Â'=>'a','Ã'=>'a','Ä'=>'a',
            'é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','É'=>'e','È'=>'e','Ê'=>'e','Ë'=>'e',
            'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','Í'=>'i','Ì'=>'i','Î'=>'i','Ï'=>'i',
            'ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','Ó'=>'o','Ò'=>'o','Ô'=>'o','Õ'=>'o','Ö'=>'o',
            'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','Ú'=>'u','Ù'=>'u','Û'=>'u','Ü'=>'u',
            'ç'=>'c','Ç'=>'c','-'=>' ',
        ]);
        $nome = preg_replace('/[^a-z0-9 ]/', '', strtolower($nome));
        return trim(preg_replace('/ +/', ' ', $nome));
    }
}
