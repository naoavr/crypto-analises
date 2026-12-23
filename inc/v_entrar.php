<?php defined('IDDCHAIN') or exit; ?><!doctype html><html lang="pt"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#05201b"><meta name="robots" content="noindex"><title>Entrar · NAO Crypto Análises</title><link rel="icon" href="assets/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="assets/app.css?<?= VERSAO ?>"><link rel="stylesheet" href="assets/entrada.css?<?= VERSAO ?>"><script src="assets/entrada.js?<?= VERSAO ?>" defer></script></head>
<body class="porta"><canvas aria-hidden="true"></canvas>
<header><img src="assets/logo-horizontal-escuro.svg" alt="NAO Crypto Análises" height="64"></header>
<main><h1>Siga o dinheiro,<br><em>salto a salto.</em></h1>
<form method="post" action="index.php" class="form"><?php if ($erro) echo '<p class="aviso erro" role="alert">'.e($erro).'</p>'; ?><?= campo_csrf() ?><label>Utilizador<input name="nome" autocomplete="username" required autofocus></label><label>Palavra-passe<input type="password" name="senha" autocomplete="current-password" required></label><button>Entrar</button></form></main>
</body></html>
