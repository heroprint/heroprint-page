<?php
declare(strict_types=1);
function h(string|int|float|null $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
require __DIR__.'/../admin/components/navigation.php';
require __DIR__.'/../admin/components/order-progress.php';
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>UI fixture</title><link rel="stylesheet" href="/admin/admin.css"><script defer src="/admin/quote-editor.js"></script></head><body><main><header><strong class="brand">HEROPRINT</strong></header><?php hp_admin_nav('requests');?><h1>Projektanfragen</h1><div class="request-workspace has-selection"><div class="request-list"><a class="panel request-link" href="#detail">Beispielprojekt</a></div><section class="panel request-detail" id="detail"><h2>Auftragsdetails</h2><?php hp_order_progress('production');?><form data-calc="cad"><label>Minuten<input name="minutes" type="number" value="60"></label><label>CAD €/h<input name="cad_rate" type="number" value="20"></label><p data-preview aria-live="polite"></p></form></section></div></main></body></html>
