<?php include_once 'inc/header.php'; ?>

<?php
$fill = function ($text, array $values) {
	foreach (array_values($values) as $i => $v)
		$text = str_replace('%' . ($i + 1), $v, $text);
	return $text;
};
?>

<div id="content-wrapper" class="d-flex flex-column">

	<!-- Main Content -->
	<div id="content">

		<?php include_once 'inc/navbar.php'; ?>

		<div class="container-fluid">

			<div class="my-4">
				<h1 class="h3 mb-2 text-800"><span class="bg-primary rounded px-1 text-light"><i class="fas fa-sync"></i> <?= lang("admin_h409") ?></span></h1>
			</div>

			<!-- Store files -->
			<div class="card shadow mb-4">
				<div class="card-header py-3"><h6 class="m-0 font-weight-bold text-primary"><i class="fas fa-file-code"></i> <?= lang("admin_h410") ?></h6></div>
				<div class="card-body">

					<?php if ($update_error): ?>
						<div class="alert alert-danger"><?= lang("admin_h429") ?> <?= html_escape($update_error) ?></div>
					<?php endif; ?>

					<?php if ($restored !== NULL): ?>
						<div class="alert alert-success"><?= html_escape($fill(lang("admin_h428"), array($restored))) ?></div>
					<?php endif; ?>

					<?php if ($report): ?>
						<div class="alert alert-success">
							<p class="font-weight-bold mb-1"><i class="fas fa-check-circle"></i> <?= html_escape($fill(lang("admin_h420"), array($report['from'] ?: '?', $report['to']))) ?></p>
							<p class="mb-0"><?= html_escape($fill(lang("admin_h421"), array($report['added'], $report['replaced'], $report['unchanged']))) ?></p>
							<?php foreach (array('kept' => "admin_h422", 'replaced_own' => "admin_h423") as $k => $label): ?>
								<?php if (!empty($report[$k])): ?>
									<p class="mb-1 mt-2"><?= lang($label) ?></p>
									<ul class="small mb-0" dir="ltr"><?php foreach ($report[$k] as $f) echo '<li>' . html_escape($f) . '</li>'; ?></ul>
								<?php endif; ?>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>

					<?php if ($blocked): ?>
						<div class="alert alert-secondary mb-0"><?= lang("admin_h430") ?> <?= html_escape($blocked) ?></div>
					<?php else: ?>

						<p class="mb-1"><?= lang("admin_h411") ?>: <b dir="ltr"><?= $installed !== '' ? html_escape($installed) : lang("admin_h412") ?></b></p>
						<p>
							<?= lang("admin_h413") ?>:
							<?php if ($release): ?>
								<b dir="ltr"><?= html_escape($release['version']) ?></b> <span class="text-muted small">(<?= html_escape($release['date']) ?>)</span>
							<?php elseif ($release_error): ?>
								<span class="text-danger"><?= html_escape($release_error) ?></span>
							<?php else: ?>
								?
							<?php endif; ?>
							&middot; <a href="<?= base_url("admin/upgrade?check=1") ?>"><?= lang("admin_h419") ?></a>
						</p>

						<?php if ($conflicts): ?>
							<div class="alert alert-warning">
								<p class="font-weight-bold"><i class="fas fa-exclamation-triangle"></i> <?= lang("admin_h434") ?></p>
								<p class="small"><?= in_array(NULL, $conflicts, TRUE) ? lang("admin_h436") : lang("admin_h435") ?></p>
								<?php echo form_open("admin/upgrade", array("id" => "update-form")); ?>
									<input type="hidden" name="action" value="confirm">
									<input type="hidden" name="version" value="<?= html_escape($release['version']) ?>">
									<div class="bg-white rounded p-2 mb-2" style="max-height:320px;overflow:auto">
										<?php $i = 0; foreach ($conflicts as $path => $edited): $i++; ?>
											<div class="custom-control custom-checkbox">
												<input type="checkbox" class="custom-control-input conflict" id="conflict-<?= $i ?>" name="replace[]" value="<?= html_escape($path) ?>">
												<label class="custom-control-label small" for="conflict-<?= $i ?>">
													<span dir="ltr" class="text-monospace"><?= html_escape($path) ?></span>
													<span class="badge badge-<?= $edited ? 'warning' : 'secondary' ?>"><?= $edited ? lang("admin_h437") : lang("admin_h438") ?></span>
												</label>
											</div>
										<?php endforeach; ?>
									</div>
									<p class="small"><a href="#" onclick="$('.conflict').prop('checked', true); return false;"><?= lang("admin_h439") ?></a></p>
									<button type="submit" class="btn btn-warning" id="update-btn"><i class="fas fa-cloud-download-alt"></i> <?= lang("admin_h440") ?></button>
									<a href="<?= base_url("admin/upgrade") ?>" class="btn btn-link"><?= lang("admin_h441") ?></a>
								<?php echo form_close(); ?>
							</div>
						<?php elseif ($newer): ?>
							<div class="alert alert-info">
								<p class="font-weight-bold"><i class="fas fa-gift"></i> <?= lang("admin_h414") ?></p>
								<p class="small"><?= lang("admin_h417") ?></p>
								<p class="small"><i class="fas fa-exclamation-triangle text-warning"></i> <?= lang("admin_h442") ?></p>
								<?php if (trim($release['notes']) !== ''): ?>
									<details class="mb-3">
										<summary><?= lang("admin_h431") ?></summary>
										<pre class="small bg-white p-2 mt-2 mb-0" dir="auto" style="white-space:pre-wrap"><?= html_escape($release['notes']) ?></pre>
									</details>
								<?php endif; ?>
								<?php echo form_open("admin/upgrade", array("id" => "update-form")); ?>
									<input type="hidden" name="action" value="update">
									<button type="submit" class="btn btn-primary" id="update-btn"
										onclick="return confirm(<?= html_escape(json_encode($fill(lang("admin_h418"), array($release['version'])))) ?>);">
										<i class="fas fa-cloud-download-alt"></i> <?= lang("admin_h416") ?>
									</button>
								<?php echo form_close(); ?>
							</div>
						<?php elseif ($release): ?>
							<p class="text-success mb-0"><i class="fas fa-check"></i> <?= lang("admin_h415") ?></p>
						<?php endif; ?>

						<?php if ($backups): ?>
							<hr>
							<h6 class="font-weight-bold"><?= lang("admin_h425") ?></h6>
							<div class="table-responsive">
								<table class="table table-sm table-bordered mb-0 small">
									<tbody>
										<?php foreach ($backups as $b): ?>
											<tr>
												<td dir="ltr"><?= html_escape($b['date']) ?></td>
												<td dir="ltr"><?= html_escape(($b['from'] ?: '?') . ' → ' . $b['to']) ?></td>
												<td><?= (int) $b['files'] ?> files &middot; <?= round($b['size'] / 1048576, 1) ?> MB</td>
												<td class="text-center">
													<?php echo form_open("admin/upgrade", array("class" => "d-inline")); ?>
														<input type="hidden" name="action" value="restore">
														<button type="submit" name="backup" value="<?= html_escape($b['name']) ?>" class="btn btn-sm btn-outline-secondary py-0"
															onclick="return confirm(<?= html_escape(json_encode(lang("admin_h427"))) ?>);"><i class="fas fa-undo"></i> <?= lang("admin_h426") ?></button>
													<?php echo form_close(); ?>
												</td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							</div>
						<?php endif; ?>

					<?php endif; ?>
				</div>
			</div>

			<!-- Database -->
			<div class="card shadow mb-4">
				<div class="card-header py-3"><h6 class="m-0 font-weight-bold text-primary"><i class="fas fa-database"></i> <?= lang("admin_h432") ?></h6></div>
				<div class="card-body">

					<?php if ($error): ?>
						<div class="alert alert-danger">The update failed: <?php echo html_escape($error); ?></div>
					<?php elseif ($log !== NULL): ?>
						<div class="alert alert-success">The database was updated.</div>
					<?php endif; ?>

					<p>Database version: <b><?php echo (int) $current; ?></b> &middot; this release needs: <b><?php echo (int) $latest; ?></b></p>

					<?php if ($current < $latest): ?>
						<p>Take a backup of the database first. The update only adds what is missing, it can be run again safely.</p>
						<?php echo form_open("admin/upgrade", array("id" => "db-form")); ?>
							<button type="submit" class="btn btn-warning"><i class="fas fa-sync"></i> Update the database</button>
						<?php echo form_close(); ?>
						<?php if ($report): ?>
							<p class="text-muted small mt-2 mb-0"><i class="fas fa-spinner fa-spin"></i> <?= lang("admin_h424") ?></p>
						<?php endif; ?>
					<?php else: ?>
						<p class="text-success mb-0"><i class="fas fa-check"></i> The database is up to date.</p>
					<?php endif; ?>

					<?php if (!empty($log)): ?>
						<hr>
						<pre class="small mb-0"><?php foreach ($log as $line) echo html_escape($line), "\n"; ?></pre>
					<?php endif; ?>

				</div>
			</div>

		</div>
		<!-- /.container-fluid -->

	</div>

<?php include_once 'inc/footer.php'; ?>

<script>
	// one click: after new files, the new code updates the database
	<?php if ($report && $current < $latest): ?>
		document.getElementById('db-form').submit();
	<?php endif; ?>
	$('#update-form').on('submit', function () {
		$('#update-btn').prop('disabled', true).html('<i class="fas fa-spinner fa-spin"></i> ' + <?= json_encode(lang("admin_h433")) ?>);
	});
</script>
