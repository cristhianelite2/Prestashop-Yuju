<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Autorización Yuju</title>
    <style>
        :root {
            --bg: #0f172a;
            --card: #ffffff;
            --ink: #0f172a;
            --muted: #64748b;
            --line: #e2e8f0;
            --ok: #16a34a;
            --ok-bg: #dcfce7;
            --err: #dc2626;
            --err-bg: #fee2e2;
            --warn: #b45309;
            --warn-bg: #fef3c7;
            --info: #2563eb;
            --info-bg: #dbeafe;
            --code-bg: #0b1220;
            --code-ink: #d6e0ff;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: -apple-system, "Segoe UI", Roboto, Arial, sans-serif;
            color: var(--ink);
            background: linear-gradient(180deg, #0f172a 0, #0f172a 220px, #f1f5f9 220px);
            min-height: 100vh;
        }
        .wrap {
            width: 96%;
            max-width: 1500px;
            margin: 0 auto;
            padding: 28px 0 48px;
        }
        .brand {
            color: #94a3b8;
            font-size: 13px;
            letter-spacing: .08em;
            text-transform: uppercase;
            margin-bottom: 14px;
        }
        .hero {
            display: flex;
            gap: 20px;
            align-items: center;
            background: var(--card);
            border-radius: 16px;
            padding: 24px 28px;
            box-shadow: 0 10px 30px rgba(15, 23, 42, .25);
            border-left: 8px solid var(--err);
        }
        .hero.ok { border-left-color: var(--ok); }
        .hero .badge {
            flex: 0 0 64px;
            height: 64px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 34px;
            font-weight: 700;
            background: var(--err-bg);
            color: var(--err);
        }
        .hero.ok .badge { background: var(--ok-bg); color: var(--ok); }
        .hero h1 { margin: 0 0 6px; font-size: 26px; }
        .hero p { margin: 0; color: var(--muted); font-size: 15px; line-height: 1.5; }
        .hero .actions { margin-left: auto; display: flex; gap: 10px; flex-wrap: wrap; }
        .btn {
            border: 0;
            border-radius: 10px;
            padding: 11px 18px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            background: var(--info);
            color: #fff;
            text-decoration: none;
            display: inline-block;
        }
        .btn:hover { filter: brightness(.92); }
        .btn.ghost { background: #e2e8f0; color: var(--ink); }

        .grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-top: 20px;
        }
        @media (max-width: 960px) { .grid { grid-template-columns: 1fr; } .hero { flex-direction: column; text-align: center; } .hero .actions { margin: 0; } }

        .card {
            background: var(--card);
            border-radius: 16px;
            padding: 22px 24px;
            box-shadow: 0 2px 10px rgba(15, 23, 42, .08);
        }
        .card.full { grid-column: 1 / -1; }
        .card h2 {
            margin: 0 0 14px;
            font-size: 17px;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .step {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 26px;
            height: 26px;
            border-radius: 50%;
            background: var(--ink);
            color: #fff;
            font-size: 13px;
        }
        .callout {
            background: var(--err-bg);
            color: #7f1d1d;
            border-radius: 12px;
            padding: 14px 16px;
            line-height: 1.55;
            font-size: 14px;
            margin-top: 14px;
        }
        .compare {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }
        @media (max-width: 700px) { .compare { grid-template-columns: 1fr; } }
        .box {
            border-radius: 12px;
            padding: 12px 14px;
            border: 1px solid var(--line);
            min-width: 0;
        }
        .box.got { background: var(--err-bg); border-color: #fecaca; }
        .box.want { background: var(--ok-bg); border-color: #bbf7d0; }
        .label {
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .08em;
            text-transform: uppercase;
            margin-bottom: 6px;
            color: var(--muted);
        }
        .box.got .label { color: var(--err); }
        .box.want .label { color: var(--ok); }
        code, pre {
            font-family: Consolas, Monaco, "Courier New", monospace;
            font-size: 13px;
        }
        .box code { word-break: break-all; line-height: 1.5; }

        .attempt {
            border: 1px solid var(--line);
            border-radius: 14px;
            margin-top: 16px;
            overflow: hidden;
        }
        .attempt-head {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 16px;
            background: #f8fafc;
            border-bottom: 1px solid var(--line);
            flex-wrap: wrap;
        }
        .attempt-head .name { font-weight: 700; }
        .pill {
            border-radius: 999px;
            padding: 3px 11px;
            font-size: 12px;
            font-weight: 700;
        }
        .pill.bad { background: var(--err-bg); color: var(--err); }
        .pill.good { background: var(--ok-bg); color: var(--ok); }
        .pill.neutral { background: var(--info-bg); color: var(--info); }
        .cols {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
        }
        @media (max-width: 1100px) { .cols { grid-template-columns: 1fr; } }
        .col { padding: 14px 16px; min-width: 0; border-right: 1px solid var(--line); }
        .col:last-child { border-right: 0; }
        @media (max-width: 1100px) { .col { border-right: 0; border-bottom: 1px solid var(--line); } }
        .col .label { display: flex; align-items: center; gap: 6px; }
        .dot { width: 9px; height: 9px; border-radius: 50%; display: inline-block; }
        .dot.req { background: var(--info); }
        .dot.res { background: var(--err); }
        .dot.exp { background: var(--ok); }
        pre.code {
            margin: 0;
            background: var(--code-bg);
            color: var(--code-ink);
            padding: 12px 14px;
            border-radius: 10px;
            white-space: pre-wrap;
            word-break: break-all;
            line-height: 1.55;
            max-height: 340px;
            overflow: auto;
        }

        table.kv { width: 100%; border-collapse: collapse; font-size: 13px; }
        table.kv th {
            text-align: left;
            width: 150px;
            color: var(--muted);
            font-weight: 600;
            padding: 8px 10px 8px 0;
            vertical-align: top;
            border-bottom: 1px solid var(--line);
        }
        table.kv td {
            padding: 8px 0;
            border-bottom: 1px solid var(--line);
            word-break: break-all;
            font-family: Consolas, Monaco, monospace;
        }
        table.kv tr:last-child th, table.kv tr:last-child td { border-bottom: 0; }
        .tag { padding: 2px 8px; border-radius: 6px; font-size: 12px; font-weight: 700; font-family: inherit; }
        .tag.no { background: var(--err-bg); color: var(--err); }
        .tag.yes { background: var(--ok-bg); color: var(--ok); }

        .next li { margin-bottom: 8px; line-height: 1.5; font-size: 14px; }
        .next { margin: 0; padding-left: 20px; }
        .hint { color: var(--muted); font-size: 12px; margin-top: 10px; }
    </style>
</head>
<body>
<div class="wrap">
    <div class="brand">Integración Yuju · Autorización OAuth</div>

    {if $success}
        <div class="hero ok">
            <div class="badge">✓</div>
            <div>
                <h1>¡Autorización exitosa!</h1>
                <p>La conexión con Yuju se ha establecido correctamente.
                {if isset($admin_redirect_url) && $admin_redirect_url}Redirigiendo al módulo de configuración…{/if}</p>
            </div>
            <div class="actions">
                {if isset($admin_redirect_url) && $admin_redirect_url}
                    <a class="btn" href="{$admin_redirect_url|escape:'html':'UTF-8'}">Ir al módulo</a>
                {else}
                    <button class="btn" type="button" onclick="window.close()">Cerrar</button>
                {/if}
            </div>
        </div>
    {else}
        <div class="hero">
            <div class="badge">✗</div>
            <div>
                <h1>No se pudo autorizar la conexión</h1>
                <p>Yuju devolvió la respuesta de abajo. Aquí puedes ver qué llegó, qué se envió y qué se esperaba.</p>
            </div>
            <div class="actions">
                <button class="btn ghost" type="button" id="copy-report">Copiar reporte</button>
                <button class="btn" type="button" onclick="if (window.history.length > 1) { window.history.back(); } else { window.location.href = '/'; }">Volver</button>
            </div>
        </div>

        <div class="grid" id="report">
            <div class="card full">
                <h2>Motivo del error</h2>
                <div class="callout">{$error|escape:'html':'UTF-8'}</div>
            </div>

            {if isset($show_debug) && $show_debug}
                {if isset($debug_info.oauth_trace.callback)}
                    <div class="card full">
                        <h2><span class="step">1</span> Yuju redirigió a este módulo</h2>
                        <div class="compare">
                            <div class="box got">
                                <div class="label">Lo que llegó</div>
                                <code>{$debug_info.oauth_trace.callback.received|escape:'html':'UTF-8'}</code>
                            </div>
                            <div class="box want">
                                <div class="label">Lo que se esperaba</div>
                                <code>{$debug_info.oauth_trace.callback.expected|escape:'html':'UTF-8'}</code>
                            </div>
                        </div>
                    </div>
                {/if}

                {if isset($debug_info.oauth_trace.http_trace) && $debug_info.oauth_trace.http_trace}
                    <div class="card full">
                        <h2><span class="step">2</span> Peticiones del módulo a Yuju</h2>
                        {foreach from=$debug_info.oauth_trace.http_trace item=ex name=ex}
                            <div class="attempt">
                                <div class="attempt-head">
                                    <span class="name">Intento {$smarty.foreach.ex.iteration}</span>
                                    <span class="pill neutral">{$ex.title|escape:'html':'UTF-8'}</span>
                                    {if isset($ex.http_code)}
                                        <span class="pill {if $ex.http_code >= 200 && $ex.http_code < 300}good{else}bad{/if}">HTTP {$ex.http_code|intval}</span>
                                    {/if}
                                </div>
                                <div class="cols">
                                    <div class="col">
                                        <div class="label"><span class="dot req"></span> Petición enviada</div>
                                        <pre class="code">{$ex.request|escape:'html':'UTF-8'}</pre>
                                    </div>
                                    <div class="col">
                                        <div class="label"><span class="dot res"></span> Respuesta recibida</div>
                                        <pre class="code">{$ex.response|escape:'html':'UTF-8'}</pre>
                                    </div>
                                    <div class="col">
                                        <div class="label"><span class="dot exp"></span> Respuesta esperada</div>
                                        <pre class="code">{$ex.expected|escape:'html':'UTF-8'}</pre>
                                    </div>
                                </div>
                            </div>
                        {/foreach}
                        <p class="hint">Por seguridad, Client ID, Secret y código se muestran enmascarados.</p>
                    </div>
                {/if}

                <div class="card">
                    <h2>Parámetros recibidos</h2>
                    <table class="kv">
                        <tr><th>code</th><td>{if $debug_info.code_param}<span class="tag yes">recibido</span> {$debug_info.code_param|escape:'html':'UTF-8'}{else}<span class="tag no">NO RECIBIDO</span>{/if}</td></tr>
                        <tr><th>state</th><td>{if $debug_info.state_param}{$debug_info.state_param|escape:'html':'UTF-8'}{else}<span class="tag no">NO RECIBIDO</span>{/if}</td></tr>
                        <tr><th>error</th><td>{if $debug_info.error_param}{$debug_info.error_param|escape:'html':'UTF-8'}{else}ninguno{/if}</td></tr>
                        {foreach from=$debug_info.get_params key=key item=value}
                            <tr><th>{$key|escape:'html':'UTF-8'}</th><td>{$value|escape:'html':'UTF-8'}</td></tr>
                        {/foreach}
                    </table>
                </div>

                <div class="card">
                    <h2>URL solicitada</h2>
                    <table class="kv">
                        <tr><th>Ruta</th><td>{$debug_info.request_uri|escape:'html':'UTF-8'}</td></tr>
                        <tr><th>Query string</th><td>{$debug_info.query_string|escape:'html':'UTF-8'}</td></tr>
                    </table>
                    <h2 style="margin-top:22px;">Qué hacer</h2>
                    <ol class="next">
                        <li>Revisa que Client ID y Secret correspondan a la app de la cuenta nueva en Yuju.</li>
                        <li>Conecta la app a la tienda desde Yuju (Configuraciones &gt; Aplicaciones).</li>
                        <li>Si Yuju sigue enviando <strong>ref</strong> en lugar de <strong>code</strong>, copia el reporte y envíalo a soporte de Yuju.</li>
                    </ol>
                </div>
            {/if}
        </div>
    {/if}
</div>

<script>
    {if $success}
        setTimeout(function() {
            {if isset($admin_redirect_url) && $admin_redirect_url}
                window.location.href = '{$admin_redirect_url|escape:'javascript':'UTF-8'}';
            {else}
                window.close();
            {/if}
        }, 2000);
    {/if}

    // Copiar el reporte completo como texto
    (function () {
        var btn = document.getElementById('copy-report');
        var report = document.getElementById('report');
        if (!btn || !report) { return; }
        btn.addEventListener('click', function () {
            var text = report.innerText;
            var done = function () { btn.textContent = '¡Copiado!'; setTimeout(function () { btn.textContent = 'Copiar reporte'; }, 1800); };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(done);
            } else {
                var ta = document.createElement('textarea');
                ta.value = text; document.body.appendChild(ta); ta.select();
                try { document.execCommand('copy'); done(); } catch (e) { /* sin acción */ }
                document.body.removeChild(ta);
            }
        });
    })();

    // Notificar a la ventana padre si existe
    if (window.opener) {
        window.opener.postMessage({
            type: 'yuju_oauth_result',
            success: {if $success}true{else}false{/if},
            message: '{if $success}Autorización exitosa{else}{$error|escape:"javascript":"UTF-8"}{/if}'
        }, '*');
    }
</script>
</body>
</html>
