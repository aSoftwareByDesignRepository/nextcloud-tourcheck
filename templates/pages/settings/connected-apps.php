<?php
/** FM-04 Connected apps (read-only probe). @var array $_ @var \OCP\IL10N $l */
$rows = [
	['name' => $l->t('ArbeitszeitCheck (working time)'), 'class' => 'OCA\\ArbeitszeitCheck\\Public\\ExternalStampDraftFacade'],
	['name' => $l->t('MaintenanceCheck (maintenance)'), 'class' => 'OCA\\MaintenanceCheck\\Public\\MnAttentionReadFacade'],
	['name' => $l->t('InvoiceCheck (invoices)'), 'class' => 'OCA\\InvoiceCheck\\Public\\IcAttentionReadFacade'],
	['name' => $l->t('DutyCheck (duty roster)'), 'class' => 'OCA\\DutyCheck\\Public\\ShiftRoundLinkReadFacade'],
];
$tckAnyLive = false;
foreach ($rows as $row) {
	if (class_exists((string)$row['class'])) {
		$tckAnyLive = true;
		break;
	}
}
?>
<div>
	<p class="tck-field-hint"><?php p($l->t('This app can connect to other Check apps when they are installed. Nothing here is required — it works on its own.')); ?></p>
	<?php if (!$tckAnyLive): ?>
		<p class="tck-field-hint"><?php p($l->t('No other Check apps installed. When you add more, they show up here automatically.')); ?></p>
	<?php endif; ?>
	<table class="tck-table tck-table--cards">
		<thead>
			<tr>
				<th scope="col"><?php p($l->t('App')); ?></th>
				<th scope="col"><?php p($l->t('Status')); ?></th>
			</tr>
		</thead>
		<tbody>
		<?php foreach ($rows as $row): ?>
			<tr>
				<td data-cell="<?php p($l->t('App')); ?>"><?php p($row['name']); ?></td>
				<td data-cell="<?php p($l->t('Status')); ?>"><?php p(class_exists((string)$row['class']) ? $l->t('Live') : $l->t('Not installed / integration not available')); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
</div>
