<?php
defined('IDDCHAIN') or exit;
const VERSAO = '0.9.3';
const REPOSITORIO = 'naoavr/crypto-analises';
date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');
require __DIR__.'/bd.php';
require __DIR__.'/util.php';
require __DIR__.'/endereco.php';
require __DIR__.'/http.php';
require __DIR__.'/recolha.php';
require __DIR__.'/sinais.php';
require __DIR__.'/casos.php';
require __DIR__.'/atualizar.php';
require __DIR__.'/vigilancia.php';
require __DIR__.'/recorrencias.php';
require __DIR__.'/marcadas.php';
require __DIR__.'/contas.php';
require __DIR__.'/intervenientes.php';
