<?php
if (!defined('APP_ENTRY_POINT')) { http_response_code(404); exit; }
$appRoot = dirname(__DIR__, 4);
require_once $appRoot . '/auth.php';
checkPermission('manage_accounting');
require_once $appRoot . '/db_connection.php';
require_once $appRoot . '/app/Core/MemberEncryption.php';
$db = new Database();
$conn = $db->getConnection();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$crypto = new MemberEncryption($appRoot);

function exportH($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function exportCents(MemberEncryption $crypto, ?string $value): int {
    if ($value === null || $value === '') return 0;
    return (int)round((float)$crypto->decrypt($value) * 100);
}
function exportMoney(int $cents): string { return number_format($cents / 100, 2, ',', '.') . ' €'; }
function exportTaxLabel(?string $area): string {
    return ['ideell'=>'Ideeller Bereich','asset_management'=>'Vermögensverwaltung','purpose_operation'=>'Zweckbetrieb','commercial_business'=>'Steuerpflichtiger wirtschaftlicher Geschäftsbetrieb'][$area ?? ''] ?? 'Nicht zugeordnet';
}

$yearId = (int)($_GET['jahr'] ?? 0);
$month = (string)($_GET['monat'] ?? '');
if (!$yearId || !preg_match('/^\d{4}-\d{2}$/', $month) || (int)substr($month,5,2) < 1 || (int)substr($month,5,2) > 12) {
    http_response_code(400); exit('Ungültiger Monat oder ungültiges Geschäftsjahr.');
}
$monthStart = $month . '-01';
$monthEnd = (new DateTimeImmutable($monthStart))->modify('last day of this month')->format('Y-m-d');
$q = $conn->prepare('SELECT * FROM accounting_fiscal_years WHERE id=?');
$q->execute([$yearId]);
$year = $q->fetch(PDO::FETCH_ASSOC);
if (!$year || $monthStart < $year['start_date'] || $monthEnd > $year['end_date']) { http_response_code(404); exit('Der Monat gehört nicht zum angegebenen Geschäftsjahr.'); }
$q = $conn->prepare('SELECT is_locked FROM accounting_month_closures WHERE fiscal_year_id=? AND month_start=?');
$q->execute([$yearId, $monthStart]);
if ((int)$q->fetchColumn() !== 1) { http_response_code(403); exit('Exporte sind nur für festgeschriebene Monate verfügbar.'); }

$monthNames = [1=>'Januar',2=>'Februar',3=>'März',4=>'April',5=>'Mai',6=>'Juni',7=>'Juli',8=>'August',9=>'September',10=>'Oktober',11=>'November',12=>'Dezember'];
$monthLabel = $monthNames[(int)substr($month,5,2)] . ' ' . substr($month,0,4);

// Alle Buchungen des Monats laden und sensible Felder erst nach dem Abruf entschlüsseln.
$q = $conn->prepare('SELECT * FROM accounting_bookings WHERE fiscal_year_id=? AND booking_date>=? AND booking_date<=? ORDER BY booking_date,id');
$q->execute([$yearId,$monthStart,$monthEnd]);
$bookings = $q->fetchAll(PDO::FETCH_ASSOC);
$legacyNames = [];
foreach ($conn->query('SELECT id,name_enc FROM accounting_categories') as $cat) {
    try { $legacyNames[(int)$cat['id']] = (string)$crypto->decrypt($cat['name_enc']); } catch (Throwable $e) { $legacyNames[(int)$cat['id']] = ''; }
}
$openingBank = exportCents($crypto, $year['opening_bank_enc'] ?? null);
$openingCash = exportCents($crypto, $year['opening_cash_enc'] ?? null);
$q = $conn->prepare('SELECT * FROM accounting_bookings WHERE fiscal_year_id=? AND booking_date<? ORDER BY booking_date,id');
$q->execute([$yearId,$monthStart]);
foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $before) {
    $amount = exportCents($crypto, $before['amount_enc']);
    if ($before['booking_type']==='income') { if ($before['payment_channel']==='bank') $openingBank += $amount; else $openingCash += $amount; }
    elseif ($before['booking_type']==='expense') { if ($before['payment_channel']==='bank') $openingBank -= $amount; else $openingCash -= $amount; }
    elseif ($before['transfer_from']==='bank') { $openingBank -= $amount; $openingCash += $amount; }
    else { $openingCash -= $amount; $openingBank += $amount; }
}
$bankBalance=$openingBank; $cashBalance=$openingCash; $income=0; $expense=0; $taxTotals=[];
foreach ($bookings as &$b) {
    $b['amount_cents'] = exportCents($crypto,$b['amount_enc']);
    $b['description'] = (string)$crypto->decrypt($b['description_enc']);
    $b['paper_reference'] = !empty($b['paper_reference_enc']) ? (string)$crypto->decrypt($b['paper_reference_enc']) : '';
    $b['category_name'] = !empty($b['category_enc']) ? (string)$crypto->decrypt($b['category_enc']) : ($legacyNames[(int)($b['category_id']??0)] ?? '');
    if ($b['booking_type']==='income') { $income += $b['amount_cents']; if($b['payment_channel']==='bank')$bankBalance+=$b['amount_cents'];else$cashBalance+=$b['amount_cents']; }
    elseif ($b['booking_type']==='expense') { $expense += $b['amount_cents']; if($b['payment_channel']==='bank')$bankBalance-=$b['amount_cents'];else$cashBalance-=$b['amount_cents']; }
    elseif ($b['transfer_from']==='bank') { $bankBalance-=$b['amount_cents'];$cashBalance+=$b['amount_cents']; }
    else { $cashBalance-=$b['amount_cents'];$bankBalance+=$b['amount_cents']; }
    $b['bank_balance']=$bankBalance; $b['cash_balance']=$cashBalance;
    if ($b['booking_type']!=='transfer') { $area=$b['tax_area']??''; if(!isset($taxTotals[$area]))$taxTotals[$area]=['income'=>0,'expense'=>0]; if($b['booking_type']==='income')$taxTotals[$area]['income']+=$b['amount_cents'];else$taxTotals[$area]['expense']+=$b['amount_cents']; }
}
unset($b);

$q=$conn->prepare('SELECT r.*,u.full_name AS performed_by_name FROM accounting_bank_reconciliations r LEFT JOIN users u ON u.id=r.created_by WHERE r.fiscal_year_id=? AND r.reconciled_until>=? AND r.reconciled_until<=? ORDER BY r.created_at DESC,r.id DESC LIMIT 1');
$q->execute([$yearId,$monthStart,$monthEnd]); $bankControl=$q->fetch(PDO::FETCH_ASSOC) ?: null;
$q=$conn->prepare('SELECT c.*,u.full_name AS performed_by_name FROM accounting_cash_counts c LEFT JOIN users u ON u.id=c.created_by WHERE c.fiscal_year_id=? AND c.counted_on>=? AND c.counted_on<=? ORDER BY c.counted_on DESC,c.created_at DESC,c.id DESC');
$q->execute([$yearId,$monthStart,$monthEnd]); $cashCounts=$q->fetchAll(PDO::FETCH_ASSOC);
foreach($cashCounts as &$c){$c['actual_cents']=exportCents($crypto,$c['actual_amount_enc']);$c['calculated_cents']=exportCents($crypto,$c['calculated_amount_enc']);$c['difference_cents']=$c['actual_cents']-$c['calculated_cents'];$c['note']=!empty($c['note_enc'])?(string)$crypto->decrypt($c['note_enc']):'';}unset($c);

$format=(string)($_GET['format']??'');
if ($format==='csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="Buchungen_'.$month.'.csv"');
    echo "\xEF\xBB\xBF";
    $out=fopen('php://output','w');
    fputcsv($out,['Datum','Buchungsart','Zahlungsweg','Von','Nach','Beschreibung','Kategorie','Steuerlicher Tätigkeitsbereich','Betrag EUR','Bankbestand EUR','Barkasse EUR','Papierbeleg-Referenz'],';');
    foreach($bookings as $b){
        $type=['income'=>'Einnahme','expense'=>'Ausgabe','transfer'=>'Umbuchung'][$b['booking_type']]??$b['booking_type'];
        $channel=$b['booking_type']==='transfer'?'':($b['payment_channel']==='bank'?'Konto':'Barkasse');
        fputcsv($out,[date('d.m.Y',strtotime($b['booking_date'])),$type,$channel,$b['transfer_from']??'',$b['transfer_to']??'',$b['description'],$b['category_name'], $b['booking_type']==='transfer'?'':exportTaxLabel($b['tax_area']??null),number_format($b['amount_cents']/100,2,'.',''),number_format($b['bank_balance']/100,2,'.',''),number_format($b['cash_balance']/100,2,'.',''),$b['paper_reference']],';');
    }
    fclose($out); exit;
}
$print = ($format==='print');
?>
<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Monatsexporte – <?=exportH($monthLabel)?></title>
<link rel="stylesheet" href="assets/css/style.css"><link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
body{background:#f5f6f8;color:#273444;font-family:Arial,sans-serif}.export-wrap{max-width:1100px;margin:24px auto;padding:0 16px}.export-card{background:#fff;border:1px solid #e1e5eb;border-radius:9px;padding:22px;margin:16px 0}.export-actions{display:flex;gap:12px;flex-wrap:wrap;margin-top:18px}.export-button{display:inline-flex;align-items:center;gap:9px;padding:11px 16px;border:1px solid #cbd5e1;border-radius:6px;background:#fff;color:#245b8f;text-decoration:none;font-weight:600}.export-button.primary{background:#245b8f;color:#fff;border-color:#245b8f}.export-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px}.export-stat{background:#f7f8fa;border-radius:7px;padding:14px}.export-stat small{display:block;color:#667085;margin-bottom:5px}.export-stat strong{font-size:1.15rem}.export-table{width:100%;border-collapse:collapse;font-size:13px}.export-table th,.export-table td{padding:7px 8px;border-bottom:1px solid #e5e7eb;text-align:left;vertical-align:top}.export-table th{background:#f3f5f7}.num{text-align:right!important;white-space:nowrap}.positive{color:#16803c}.negative{color:#b42318}.muted{color:#667085}.export-section{margin-top:24px}.export-section h2{font-size:18px;margin:0 0 10px}.export-top{display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap}.export-top h1{margin:0}.export-back{color:#245b8f;text-decoration:none}@media print{body{background:#fff}.export-wrap{max-width:none;margin:0;padding:0}.export-card{border:0;padding:0;margin:0 0 18px}.no-print{display:none!important}.export-table{font-size:10px}.export-table th,.export-table td{padding:4px 5px}h1{font-size:22px}}
</style></head><body><main class="export-wrap">
<?php if(!$print): ?><header class="export-top no-print"><div><a class="export-back" href="buchungen.php?jahr=<?=$yearId?>#buchungen-liste"><i class="fas fa-arrow-left"></i> Zurück zu den Buchungen</a><h1>Exporte: <?=exportH($monthLabel)?></h1><p class="muted">Der Monat ist festgeschrieben. Die folgenden Exporte beziehen sich auf diesen gespeicherten Monatsstand.</p></div><span class="export-button"><i class="fas fa-lock"></i> Festgeschrieben</span></header><?php else: ?><header class="export-top"><div><h1>Monatsbericht – <?=exportH($monthLabel)?></h1><p>Geschäftsjahr <?=exportH($year['label'])?> · Festgeschriebener Monat</p></div><button class="export-button no-print" onclick="window.print()"><i class="fas fa-file-pdf"></i> Als PDF speichern / drucken</button></header><?php endif; ?>
<?php if(!$print): ?><section class="export-card no-print"><h2>Verfügbare Exporte</h2><p>Die Druckansicht enthält Buchungsübersicht, Monatswerte sowie vorhandene Kontrollen. Im Druckdialog kann sie als PDF gespeichert werden.</p><div class="export-actions"><a class="export-button primary" href="exporte.php?jahr=<?=$yearId?>&monat=<?=exportH($month)?>&format=print" target="_blank"><i class="fas fa-file-pdf"></i> Buchungsübersicht als PDF</a><a class="export-button" href="exporte.php?jahr=<?=$yearId?>&monat=<?=exportH($month)?>&format=csv"><i class="fas fa-file-csv"></i> Buchungen als CSV / Excel</a></div></section><?php endif; ?>
<section class="export-card"><h2>Monatsübersicht</h2><div class="export-grid"><div class="export-stat"><small>Einnahmen</small><strong class="positive"><?=exportH(exportMoney($income))?></strong></div><div class="export-stat"><small>Ausgaben</small><strong class="negative"><?=exportH(exportMoney($expense))?></strong></div><div class="export-stat"><small>Monatsergebnis</small><strong><?=exportH(exportMoney($income-$expense))?></strong></div><div class="export-stat"><small>Bankbestand zum Monatsende</small><strong><?=exportH(exportMoney($bankBalance))?></strong></div><div class="export-stat"><small>Barkassenbestand zum Monatsende</small><strong><?=exportH(exportMoney($cashBalance))?></strong></div><div class="export-stat"><small>Anzahl Buchungen</small><strong><?=count($bookings)?></strong></div></div></section>
<section class="export-card export-section"><h2>Buchungen</h2><div style="overflow-x:auto"><table class="export-table"><thead><tr><th>Datum</th><th>Beschreibung</th><th>Kategorie</th><th>Tätigkeitsbereich</th><th>Art / Zahlungsweg</th><th class="num">Betrag</th><th class="num">Bankbestand</th><th class="num">Barkasse</th><th>Beleg</th></tr></thead><tbody>
<?php foreach($bookings as $b): ?><tr><td><?=date('d.m.Y',strtotime($b['booking_date']))?></td><td><?=exportH($b['description'])?></td><td><?=exportH($b['category_name']?:'–')?></td><td><?=$b['booking_type']==='transfer'?'–':exportH(exportTaxLabel($b['tax_area']??null))?></td><td><?php if($b['booking_type']==='transfer'):?>Umbuchung<br><small><?=($b['transfer_from']==='bank'?'Konto':'Barkasse')?> → <?=($b['transfer_to']==='bank'?'Konto':'Barkasse')?></small><?php else:?><?=$b['booking_type']==='income'?'Einnahme':'Ausgabe'?> · <?=$b['payment_channel']==='bank'?'Konto':'Barkasse'?><?php endif;?></td><td class="num"><?=($b['booking_type']==='expense'?'−':($b['booking_type']==='income'?'+':''))?><?=exportH(exportMoney($b['amount_cents']))?></td><td class="num"><?=exportH(exportMoney($b['bank_balance']))?></td><td class="num"><?=exportH(exportMoney($b['cash_balance']))?></td><td><?=exportH($b['paper_reference']?:'–')?></td></tr><?php endforeach; ?>
<?php if(!$bookings): ?><tr><td colspan="9" class="muted">Keine Buchungen in diesem Monat.</td></tr><?php endif; ?></tbody></table></div></section>
<section class="export-card export-section"><h2>Steuerliche Tätigkeitsbereiche</h2><table class="export-table"><thead><tr><th>Tätigkeitsbereich</th><th class="num">Einnahmen</th><th class="num">Ausgaben</th><th class="num">Saldo</th></tr></thead><tbody><?php foreach(['ideell','asset_management','purpose_operation','commercial_business',''] as $area): if(!isset($taxTotals[$area]))continue;$t=$taxTotals[$area];?><tr><td><?=exportH(exportTaxLabel($area))?></td><td class="num"><?=exportH(exportMoney($t['income']))?></td><td class="num"><?=exportH(exportMoney($t['expense']))?></td><td class="num"><?=exportH(exportMoney($t['income']-$t['expense']))?></td></tr><?php endforeach;?></tbody></table></section>
<section class="export-card export-section"><h2>Kontoabgleich</h2><?php if($bankControl): ?><p><strong>Abgeglichen bis:</strong> <?=date('d.m.Y',strtotime($bankControl['reconciled_until']))?> · <strong>Durchgeführt am:</strong> <?=date('d.m.Y',strtotime($bankControl['performed_on']))?><?php if(!empty($bankControl['performed_by_name'])):?> · <?=exportH($bankControl['performed_by_name'])?><?php endif;?></p><?php if(!empty($bankControl['note_enc'])):?><p><strong>Notiz:</strong> <?=exportH($crypto->decrypt($bankControl['note_enc']))?></p><?php endif;?><?php else:?><p class="muted">Für diesen Monat liegt kein Kontoabgleich vor.</p><?php endif;?></section>
<section class="export-card export-section"><h2>Kassenzählungen</h2><?php if($cashCounts): ?><table class="export-table"><thead><tr><th>Stichtag</th><th class="num">Sollbestand</th><th class="num">Gezählt</th><th class="num">Differenz</th><th>Notiz</th><th>Erfasst von</th></tr></thead><tbody><?php foreach($cashCounts as $c): ?><tr><td><?=date('d.m.Y',strtotime($c['counted_on']))?></td><td class="num"><?=exportH(exportMoney($c['calculated_cents']))?></td><td class="num"><?=exportH(exportMoney($c['actual_cents']))?></td><td class="num"><?=exportH(exportMoney($c['difference_cents']))?></td><td><?=exportH($c['note'])?></td><td><?=exportH($c['performed_by_name']??'')?></td></tr><?php endforeach;?></tbody></table><?php else:?><p class="muted">Für diesen Monat liegt keine Kassenzählung vor.</p><?php endif;?></section>
<?php if($print): ?><p class="muted" style="font-size:10px;margin-top:20px">Erstellt am <?=date('d.m.Y H:i')?> · Förderverein intern · Monatsdaten <?=exportH($monthLabel)?></p><?php endif; ?>
</main><?php if($print): ?><script>window.addEventListener('load',()=>{setTimeout(()=>window.print(),250)});</script><?php endif;?></body></html>
