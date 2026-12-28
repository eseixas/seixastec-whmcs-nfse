<?php
if (!defined("WHMCS")) { die("This file cannot be accessed directly"); }

class NfsePtaxException extends \Exception
{
}

/**
 * Cotacao oficial do dolar no Banco Central (PTAX de venda) do dia anterior a data informada.
 * Sem divulgacao no dia anterior (fim de semana, feriado), vale a ultima disponivel.
 * Regra: Decreto 12.955/2026, art. 13, par. 4, incisos I e II.
 */
class NfsePtax
{
    private const URL = 'https://olinda.bcb.gov.br/olinda/servico/PTAX/versao/v1/odata/';
    private const JANELA_DIAS = 15; // cobre o maior intervalo de feriados

    /** @return array{taxa:float,data:string} data em AAAA-MM-DD */
    public function venda(\DateTimeInterface $competencia): array
    {
        $dia = new \DateTimeImmutable($competencia->format('Y-m-d'));
        $ini = $dia->modify('-' . self::JANELA_DIAS . ' days');
        $fim = $dia->modify('-1 day');
        $url = self::URL . 'CotacaoDolarPeriodo(dataInicial=@dataInicial,dataFinalCotacao=@dataFinalCotacao)'
            . '?@dataInicial=%27' . $ini->format('m-d-Y') . '%27&@dataFinalCotacao=%27' . $fim->format('m-d-Y')
            . '%27&%24format=json';

        $dados = json_decode((string)$this->baixar($url), true);
        $melhor = null;
        foreach ((is_array($dados) && is_array($dados['value'] ?? null)) ? $dados['value'] : array() as $linha) {
            $data = substr((string)($linha['dataHoraCotacao'] ?? ''), 0, 10);
            $taxa = $linha['cotacaoVenda'] ?? null;
            $taxa = is_numeric($taxa) ? (float)$taxa : 0.0;
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $data, $p) || !checkdate((int)$p[2], (int)$p[3], (int)$p[1])
                || !is_finite($taxa) || $taxa <= 0
                || $data < $ini->format('Y-m-d') || $data > $fim->format('Y-m-d')) {
                continue;
            }
            if ($melhor === null || $data > $melhor['data']) {
                $melhor = array('taxa' => $taxa, 'data' => $data);
            }
        }
        if ($melhor === null) {
            throw new NfsePtaxException('Nao foi possivel obter a cotacao do dolar no Banco Central. '
                . 'A nota nao foi emitida. Tente de novo em alguns minutos.');
        }
        return $melhor;
    }

    protected function baixar(string $url): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => array('Accept: application/json'),
        ));
        $corpo = curl_exec($ch);
        $http  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $corpo !== false && $http === 200 ? (string)$corpo : null;
    }
}
