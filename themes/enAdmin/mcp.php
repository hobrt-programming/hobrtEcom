<?php include_once 'inc/header.php'; ?>

<?php
// the commands with the new key in them, or a placeholder
$k = $new_key ?: 'YOUR_KEY';
$snippets = array(
	'claude' => 'claude mcp add --transport http hobrtecom ' . $endpoint . ' --header "Authorization: Bearer ' . $k . '"',
	'codex' => "[mcp_servers.hobrtecom]\nurl = \"" . $endpoint . "\"\nbearer_token_env_var = \"HOBRTECOM_KEY\"\n\n# then in your shell profile:\nexport HOBRTECOM_KEY=\"" . $k . "\"",
	'json' => json_encode(array('mcpServers' => array('hobrtecom' => array('url' => $endpoint, 'headers' => array('Authorization' => 'Bearer ' . $k)))), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
);
?>

<div id="content-wrapper" class="d-flex flex-column">

	<!-- Main Content -->
	<div id="content">

		<?php include_once 'inc/navbar.php'; ?>

		<div class="container-fluid">

			<div class="my-4">
				<h1 class="h3 mb-2 text-800"><span class="bg-primary rounded px-1 text-light"><i class="fas fa-robot"></i> <?= lang("admin_h349") ?></span></h1>
				<p class="text-muted mb-0"><?= lang("admin_h350") ?></p>
			</div>

			<?php if (!$ready): ?>
				<div class="alert alert-warning">
					<?= lang("admin_h253") ?> &middot; <a href="<?php echo base_url("admin/upgrade"); ?>">admin/upgrade</a>
				</div>
			<?php else: ?>

				<?php if ($revoked): ?>
					<div class="alert alert-success"><?= lang("admin_h375") ?></div>
				<?php endif; ?>

				<?php if ($new_key): ?>
					<div class="alert alert-success">
						<p class="font-weight-bold mb-2"><i class="fas fa-key"></i> <?= lang("admin_h357") ?></p>
						<div class="input-group">
							<input type="text" class="form-control text-monospace" id="new-key" value="<?= html_escape($new_key) ?>" readonly dir="ltr">
							<div class="input-group-append">
								<button type="button" class="btn btn-success mcp-copy" data-target="#new-key"><i class="fas fa-copy"></i> <?= lang("admin_h372") ?></button>
							</div>
						</div>
					</div>
				<?php endif; ?>

				<div class="row">
					<div class="col-lg-5">
						<div class="card shadow mb-4">
							<div class="card-body">
								<?php echo form_open("admin/mcp", array("autocomplete" => "off")); ?>
									<div class="form-group">
										<label for="mcp-name"><?= lang("admin_h351") ?></label>
										<input type="text" class="form-control" id="mcp-name" name="name" maxlength="100" placeholder="<?= html_escape(lang("admin_h352")) ?>" required>
									</div>
									<div class="form-group">
										<label><?= lang("admin_h353") ?></label>
										<div class="custom-control custom-radio">
											<input type="radio" class="custom-control-input" id="access-write" name="access" value="write" checked>
											<label class="custom-control-label" for="access-write"><?= lang("admin_h354") ?></label>
										</div>
										<div class="custom-control custom-radio">
											<input type="radio" class="custom-control-input" id="access-read" name="access" value="read">
											<label class="custom-control-label" for="access-read"><?= lang("admin_h355") ?></label>
										</div>
									</div>
									<button type="submit" class="btn btn-primary"><i class="fas fa-plus"></i> <?= lang("admin_h356") ?></button>
								<?php echo form_close(); ?>
							</div>
						</div>

						<div class="card shadow mb-4">
							<div class="card-body small text-muted">
								<p><i class="fas fa-shield-alt text-primary"></i> <?= lang("admin_h371") ?></p>
								<p class="mb-0"><?= lang("admin_h378") ?></p>
							</div>
						</div>
					</div>

					<div class="col-lg-7">
						<div class="card shadow mb-4">
							<div class="card-header py-3">
								<h6 class="m-0 font-weight-bold text-primary"><?= lang("admin_h366") ?></h6>
							</div>
							<div class="card-body">
								<label class="small font-weight-bold"><?= lang("admin_h358") ?></label>
								<div class="input-group input-group-sm mb-3">
									<input type="text" class="form-control text-monospace" id="mcp-endpoint" value="<?= html_escape($endpoint) ?>" readonly dir="ltr">
									<div class="input-group-append">
										<button type="button" class="btn btn-outline-primary mcp-copy" data-target="#mcp-endpoint"><i class="fas fa-copy"></i></button>
									</div>
								</div>

								<?php foreach (array('claude' => "admin_h367", 'codex' => "admin_h368", 'json' => "admin_h369") as $id => $label): ?>
									<div class="d-flex align-items-center justify-content-between">
										<label class="small font-weight-bold mb-1" for="snippet-<?= $id ?>"><?= lang($label) ?></label>
										<button type="button" class="btn btn-link btn-sm py-0 mcp-copy" data-target="#snippet-<?= $id ?>"><i class="fas fa-copy"></i> <?= lang("admin_h372") ?></button>
									</div>
									<textarea class="form-control form-control-sm text-monospace mb-3" id="snippet-<?= $id ?>" rows="<?= substr_count($snippets[$id], "\n") + 2 ?>" readonly dir="ltr" style="font-size:12px"><?= html_escape($snippets[$id]) ?></textarea>
								<?php endforeach; ?>

								<p class="small text-muted mb-0"><i class="fas fa-comment-dots text-primary"></i> <?= lang("admin_h370") ?></p>
							</div>
						</div>
					</div>
				</div>

				<div class="card shadow mb-4">
					<div class="card-header py-3">
						<h6 class="m-0 font-weight-bold text-primary"><?= lang("admin_h359") ?> (<?= count($keys) ?>)</h6>
					</div>
					<div class="card-body">
						<?php if (!$keys): ?>
							<p class="text-muted mb-0"><?= lang("admin_h365") ?></p>
						<?php else: ?>
							<div class="table-responsive">
								<table class="table table-bordered table-sm mb-0">
									<thead>
										<tr>
											<th><?= lang("admin_h351") ?></th>
											<th><?= lang("admin_h353") ?></th>
											<th><?= lang("admin_h374") ?></th>
											<th><?= lang("admin_h362") ?></th>
											<th><?= lang("admin_h360") ?></th>
											<th></th>
										</tr>
									</thead>
									<tbody>
										<?php foreach ($keys as $key): ?>
											<tr>
												<td><?= html_escape($key->name) ?> <span class="text-muted text-monospace small" dir="ltr">…<?= html_escape($key->hint) ?></span></td>
												<td><?= $key->access === 'write' ? '<span class="badge badge-warning">' . lang("admin_h376") . '</span>' : '<span class="badge badge-info">' . lang("admin_h377") . '</span>' ?></td>
												<td><?= html_escape((string) $key->username) ?></td>
												<td><?= date("Y-m-d", (int) $key->created) ?></td>
												<td><?= $key->last_used ? date("Y-m-d H:i", (int) $key->last_used) : lang("admin_h361") ?></td>
												<td class="text-center">
													<?php echo form_open("admin/mcp", array("class" => "d-inline")); ?>
														<button type="submit" name="revoke" value="<?= (int) $key->id ?>" class="btn btn-sm btn-danger py-0" onclick="return confirm('<?= html_escape(lang("admin_h364")) ?>');"><?= lang("admin_h363") ?></button>
													<?php echo form_close(); ?>
												</td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							</div>
						<?php endif; ?>
					</div>
				</div>

			<?php endif; ?>

		</div>
		<!-- /.container-fluid -->

	</div>

<?php include_once 'inc/footer.php'; ?>

<script>
	$('.mcp-copy').on('click', function () {
		var btn = $(this), el = $(btn.data('target'))[0], label = btn.html();
		el.select();
		var done = function () {
			btn.text(<?= json_encode(lang("admin_h373")) ?>);
			setTimeout(function () { btn.html(label); }, 1500);
		};
		if (navigator.clipboard && window.isSecureContext)
			navigator.clipboard.writeText(el.value).then(done);
		else if (document.execCommand('copy'))
			done();
	});
</script>
