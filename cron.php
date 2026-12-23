<?php
/* Recolha em segundo plano. Cron, de minuto a minuto:  php /caminho/para/cron.php */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
const IDDCHAIN = 1;
if (!is_file(__DIR__.'/config.php')) exit("Por instalar.\n");
require __DIR__.'/config.php';
require __DIR__.'/inc/boot.php';
atualizar_esquema();
def_gravar('cron_visto', (string)time());
trabalhar(50);
