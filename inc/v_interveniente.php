<?php defined('IDDCHAIN') or exit; $titulo = 'Interveniente · nao crypto análises'; $volta_i = url('caso', ['caso' => $cid, 'aba' => 'intervenientes']); ?>
<p class="sub"><a href="<?= $volta_i ?>">Caso <?= e($caso['ref']) ?></a></p><h1><?= $inter ? e($inter['nome'] ?: $inter['alcunha']) : 'Novo interveniente' ?></h1>
<form method="post" class="form" action="<?= url('interveniente', ['caso' => $cid] + ($inter ? ['id' => $inter['id']] : [])) ?>"><?= campo_csrf() ?><?php if ($erro_form) echo '<p class="aviso erro" role="alert">'.e($erro_form).'</p>'; ?>
<section class="folha-f"><?= campos_interveniente('0', $form, false) ?></section><div class="acoes"><button><?= $inter ? 'Guardar' : 'Acrescentar ao caso' ?></button><a class="leve alto" href="<?= $volta_i ?>">Cancelar</a></div></form>
