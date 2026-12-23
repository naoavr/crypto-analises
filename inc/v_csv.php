<?php defined('IDDCHAIN') or exit;
session_write_close(); set_time_limit(300);
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="nao_crypto_'.substr($a['addr'], 0, 12).'_'.gmdate('Ymd_Hi').'.csv"');
csv_movimentos(fopen('php://output', 'w'), $a);
