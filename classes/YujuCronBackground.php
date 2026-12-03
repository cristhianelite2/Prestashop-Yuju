<?php
/**
 * Responde de inmediato una ejecución web del cron y deja el trabajo en segundo plano.
 *
 * Proxies como Cloudflare cortan la petición (error 524) si el origen tarda más de
 * ~100 s en responder, y la auditoría puede tardar varios minutos. Se entrega
 * enseguida el informe de la ejecución anterior y la salida de la actual se va
 * guardando en un archivo para consultarla en la siguiente visita.
 */
class YujuCronBackground
{
    /** Evita que el informe se lea directamente por URL. */
    const GUARD = "<?php exit; ?>\n";

    /**
     * @param string $reportFile Ruta del informe (.php)
     */
    public static function detach($reportFile)
    {
        @ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $html = self::buildResponse($reportFile);

        while (ob_get_level() > 0 && @ob_end_clean()) {
            // Descartar buffers previos para controlar exactamente lo que se envía.
        }

        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        }

        if (function_exists('fastcgi_finish_request')) {
            echo $html;
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            echo $html;
            litespeed_finish_request();
        } else {
            if (!headers_sent()) {
                header('Content-Encoding: none');
                header('Connection: close');
                header('Content-Length: ' . strlen($html));
            }
            echo $html;
            flush();
        }

        // A partir de aquí la salida va al informe, no al navegador.
        @file_put_contents($reportFile, self::GUARD . '<p>Inicio: ' . date('Y-m-d H:i:s') . "</p>\n", LOCK_EX);
        ob_start(static function ($buffer) use ($reportFile) {
            @file_put_contents($reportFile, $buffer, FILE_APPEND | LOCK_EX);

            return '';
        }, 1024);
        register_shutdown_function(static function () {
            $error = error_get_last();
            if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                echo '<p><strong>Error fatal:</strong> ' . htmlspecialchars($error['message']) . '</p>';
            }
            echo '<p>Fin: ' . date('Y-m-d H:i:s') . "</p>\n";
        });
    }

    /**
     * Salida guardada de la última ejecución web (sin la línea de protección).
     *
     * @param string $reportFile
     *
     * @return string
     */
    public static function readReport($reportFile)
    {
        $report = is_file($reportFile) ? (string) @file_get_contents($reportFile) : '';

        return strpos($report, self::GUARD) === 0 ? substr($report, strlen(self::GUARD)) : $report;
    }

    protected static function buildResponse($reportFile)
    {
        $previous = self::readReport($reportFile);

        $banner = '<div style="font-family:sans-serif;padding:15px;margin:20px;background:#d1ecf1;color:#0c5460;'
            . 'border:1px solid #bee5eb;border-radius:4px;">'
            . '<strong>Ejecución iniciada en segundo plano (' . date('Y-m-d H:i:s') . ').</strong><br>'
            . 'Recargue en unos minutos para ver su resultado. Debajo se muestra el informe de la ejecución anterior'
            . ' (si no termina con «Fin:», sigue en curso o el servidor la interrumpió).</div>';

        return '<!DOCTYPE html><meta charset="utf-8">' . $banner
            . ($previous !== '' ? $previous : '<p style="font-family:sans-serif;margin:20px;">Aún no hay un informe anterior.</p>');
    }
}
