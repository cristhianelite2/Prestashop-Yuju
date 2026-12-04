<?php
/**
 * Descarga de reportes de Yuju (CloudFront/S3).
 *
 * Yuju entrega la URL ANTES de terminar de escribir el archivo. Mientras no existe,
 * S3 responde 403 (o 404). Por eso se espera y se reintenta LA MISMA URL:
 * pedir otra a la API choca con el bloqueo de 12h.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class YujuReportDownloader
{
    /** Pausas entre intentos, en segundos (60s en total). */
    const RETRY_DELAYS = [3, 5, 7, 10, 15, 20];

    /**
     * @param string $url
     * @param int $timeout Timeout de cada intento
     * @param callable|null $onRetry function (int $httpCode, int $delaySeconds)
     *
     * @return array{http_code:int,content:string|false,error:string,size:int,attempts:int,waited:int}
     */
    public static function download($url, $timeout = 180, $onRetry = null)
    {
        $attempts = 0;
        $waited = 0;

        while (true) {
            // Sin Authorization: la URL de descarga no lo admite
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => (int) $timeout,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_ENCODING => '',
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json',
                    'User-Agent: PrestaShop-Yuju-Module/1.0',
                ],
            ]);
            $content = curl_exec($ch);
            $result = [
                'http_code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
                'content' => $content,
                'error' => curl_error($ch),
                'size' => (int) curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD),
                'attempts' => ++$attempts,
                'waited' => $waited,
            ];
            curl_close($ch);

            $notReady = in_array($result['http_code'], [0, 403, 404], true);
            if (!$notReady || $attempts > count(self::RETRY_DELAYS)) {
                return $result;
            }

            $delay = self::RETRY_DELAYS[$attempts - 1];
            if ($onRetry) {
                call_user_func($onRetry, $result['http_code'], $delay);
            }
            sleep($delay);
            $waited += $delay;
        }
    }

    /**
     * Comprueba, sin descargar ni esperar, si el archivo ya está disponible.
     *
     * @param string $url
     *
     * @return bool
     */
    public static function isAvailable($url)
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_NOBODY => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return $code === 200;
    }
}
