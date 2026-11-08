<?php include_once 'inc/header.php'; ?>

<?php
// one row per pixel: id, token (never shown again), forget
$pixel_rows = function ($k, $rows, $token_label) {
	$rows = $rows ?: array(array('id' => '', 'token' => ''));
	foreach (array_values($rows) as $i => $r) {
		$has = $r['token'] !== '';
		echo '<div class="form-row pixel-row mb-2">'
			. '<div class="col-md-4"><input type="text" class="form-control text-monospace" name="' . $k . '[' . $i . '][id]" value="' . html_escape($r['id']) . '" placeholder="' . html_escape(lang("admin_h381")) . '" dir="ltr"></div>'
			. '<div class="col-md-6"><input type="password" class="form-control" name="' . $k . '[' . $i . '][token]" autocomplete="new-password" dir="ltr" placeholder="' . html_escape($has ? lang("admin_h383") . ' …' . substr($r['token'], -4) : $token_label) . '">'
			. ($has ? '<div class="custom-control custom-checkbox small mt-1"><input type="checkbox" class="custom-control-input" id="forget-' . $k . $i . '" name="' . $k . '[' . $i . '][forget]" value="1"><label class="custom-control-label" for="forget-' . $k . $i . '">' . lang("admin_h407") . '</label></div>'
				: ($r['id'] !== '' ? '<small class="text-muted">' . lang("admin_h406") . '</small>' : ''))
			. '</div>'
			. '<div class="col-md-2"><button type="button" class="btn btn-outline-danger btn-block pixel-remove" title="' . html_escape(lang("admin_h403")) . '"><i class="fas fa-trash-alt"></i></button></div>'
			. '</div>';
	}
};
?>

<div id="content-wrapper" class="d-flex flex-column">

	<!-- Main Content -->
	<div id="content">

		<?php include_once 'inc/navbar.php'; ?>

		<div class="container-fluid">

			<div class="my-4">
				<h1 class="h3 mb-2 text-800"><span class="bg-primary rounded px-1 text-light"><i class="fas fa-bullseye"></i> <?= lang("admin_h379") ?></span></h1>
				<p class="text-muted mb-0"><?= lang("admin_h380") ?></p>
			</div>

			<?php if ($saved): ?>
				<div class="alert alert-success"><?= lang("admin_h251") ?></div>
			<?php endif; ?>

			<?php if (is_array($test)): ?>
				<div class="card shadow mb-4">
					<div class="card-header py-3"><h6 class="m-0 font-weight-bold text-primary"><?= lang("admin_h400") ?></h6></div>
					<div class="card-body">
						<?php if (!$test): ?>
							<p class="text-muted mb-0"><?= lang("admin_h408") ?></p>
						<?php endif; ?>
						<?php foreach ($test as $r): ?>
							<div class="mb-2">
								<span class="badge badge-<?= $r['ok'] ? 'success' : 'danger' ?>"><?= $r['ok'] ? lang("admin_h401") : lang("admin_h402") ?></span>
								<strong><?= html_escape(array('fb' => 'Facebook', 'tt' => 'TikTok', 'ga' => 'GA4')[$r['platform']]) ?></strong> &middot; <?= html_escape($r['event']) ?> &middot; HTTP <?= (int) $r['http'] ?>
								<pre class="small bg-light p-2 mb-0 mt-1" dir="ltr" style="white-space:pre-wrap"><?= html_escape($r['answer']) ?></pre>
							</div>
						<?php endforeach; ?>
					</div>
				</div>
			<?php endif; ?>

			<?php echo form_open("admin/tracking", array("autocomplete" => "off")); ?>

				<div class="row">
					<div class="col-lg-6">
						<div class="card shadow mb-4">
							<div class="card-header py-3"><h6 class="m-0 font-weight-bold text-primary"><i class="fab fa-facebook"></i> Facebook / Meta</h6></div>
							<div class="card-body">
								<div class="pixel-rows" data-key="fb" data-token="<?= html_escape(lang("admin_h382")) ?>"><?php $pixel_rows('fb', $t['fb'], lang("admin_h382")); ?></div>
								<button type="button" class="btn btn-sm btn-outline-primary pixel-add mb-3"><i class="fas fa-plus"></i> <?= lang("admin_h384") ?></button>
								<p class="small text-muted"><?= lang("admin_h387") ?></p>
								<div class="form-group mb-0">
									<label for="fb_test"><?= lang("admin_h385") ?></label>
									<input type="text" class="form-control text-monospace" id="fb_test" name="fb_test" value="<?= html_escape($t['fb_test']) ?>" placeholder="TEST12345" dir="ltr">
									<small class="form-text text-muted"><?= lang("admin_h386") ?></small>
								</div>
							</div>
						</div>

						<div class="card shadow mb-4">
							<div class="card-header py-3"><h6 class="m-0 font-weight-bold text-primary"><i class="fab fa-tiktok"></i> TikTok</h6></div>
							<div class="card-body">
								<div class="pixel-rows" data-key="tt" data-token="<?= html_escape(lang("admin_h398")) ?>"><?php $pixel_rows('tt', $t['tt'], lang("admin_h398")); ?></div>
								<button type="button" class="btn btn-sm btn-outline-primary pixel-add mb-3"><i class="fas fa-plus"></i> <?= lang("admin_h384") ?></button>
								<p class="small text-muted"><?= lang("admin_h388") ?></p>
								<div class="form-group mb-0">
									<label for="tt_test"><?= lang("admin_h385") ?></label>
									<input type="text" class="form-control text-monospace" id="tt_test" name="tt_test" value="<?= html_escape($t['tt_test']) ?>" placeholder="TEST12345" dir="ltr">
									<small class="form-text text-muted"><?= lang("admin_h386") ?></small>
								</div>
							</div>
						</div>
					</div>

					<div class="col-lg-6">
						<div class="card shadow mb-4">
							<div class="card-header py-3"><h6 class="m-0 font-weight-bold text-primary"><i class="fab fa-google"></i> Google</h6></div>
							<div class="card-body">
								<div class="form-group">
									<label for="gtm"><?= lang("admin_h389") ?></label>
									<input type="text" class="form-control text-monospace" id="gtm" name="gtm" value="<?= html_escape($t['gtm']) ?>" placeholder="GTM-XXXXXXX" dir="ltr">
									<small class="form-text text-muted"><?= lang("admin_h393") ?></small>
								</div>
								<div class="form-group">
									<label for="ga4"><?= lang("admin_h390") ?></label>
									<input type="text" class="form-control text-monospace" id="ga4" name="ga4" value="<?= html_escape($t['ga4']) ?>" placeholder="G-XXXXXXXXXX" dir="ltr">
								</div>
								<div class="form-group">
									<label for="ga4_secret"><?= lang("admin_h391") ?></label>
									<input type="password" class="form-control" id="ga4_secret" name="ga4_secret" autocomplete="new-password" dir="ltr"
										placeholder="<?= $t['ga4_secret'] !== '' ? html_escape(lang("admin_h383") . ' …' . substr($t['ga4_secret'], -4)) : '' ?>">
									<?php if ($t['ga4_secret'] !== ''): ?>
										<div class="custom-control custom-checkbox small mt-1">
											<input type="checkbox" class="custom-control-input" id="ga4_forget" name="ga4_secret_forget" value="1">
											<label class="custom-control-label" for="ga4_forget"><?= lang("admin_h407") ?></label>
										</div>
									<?php endif; ?>
								</div>
								<p class="small text-muted mb-0"><?= lang("admin_h392") ?></p>
							</div>
						</div>

						<div class="card shadow mb-4">
							<div class="card-body">
								<div class="form-row">
									<div class="form-group col-6">
										<label for="country"><?= lang("admin_h394") ?></label>
										<input type="text" class="form-control text-monospace" id="country" name="country" maxlength="2" value="<?= html_escape($t['country']) ?>" dir="ltr">
										<small class="form-text text-muted"><?= lang("admin_h395") ?></small>
									</div>
									<div class="form-group col-6">
										<label for="phone_code"><?= lang("admin_h396") ?></label>
										<input type="text" class="form-control text-monospace" id="phone_code" name="phone_code" maxlength="4" value="<?= html_escape($t['phone_code']) ?>" dir="ltr">
										<small class="form-text text-muted"><?= lang("admin_h397") ?></small>
									</div>
								</div>
								<p class="small text-muted mb-0"><i class="fas fa-info-circle text-primary"></i> <?= lang("admin_h404") ?></p>
							</div>
						</div>
					</div>
				</div>

				<div class="mb-4">
					<button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> <?= lang("admin_h250") ?></button>
					<button type="submit" name="send_test" value="1" class="btn btn-outline-success"><i class="fas fa-paper-plane"></i> <?= lang("admin_h399") ?></button>
				</div>

			<?php echo form_close(); ?>

		</div>
		<!-- /.container-fluid -->

	</div>

<?php include_once 'inc/footer.php'; ?>

<script>
	var nextRow = 1000;
	$('.pixel-add').on('click', function () {
		var box = $(this).prev('.pixel-rows'), k = box.data('key'), i = nextRow++;
		var row = $('<div class="form-row pixel-row mb-2">'
			+ '<div class="col-md-4"><input type="text" class="form-control text-monospace" dir="ltr"></div>'
			+ '<div class="col-md-6"><input type="password" class="form-control" autocomplete="new-password" dir="ltr"></div>'
			+ '<div class="col-md-2"><button type="button" class="btn btn-outline-danger btn-block pixel-remove"><i class="fas fa-trash-alt"></i></button></div></div>');
		row.find('input').eq(0).attr({ name: k + '[' + i + '][id]', placeholder: <?= json_encode(lang("admin_h381")) ?> });
		row.find('input').eq(1).attr({ name: k + '[' + i + '][token]', placeholder: box.data('token') });
		box.append(row);
	});
	$(document).on('click', '.pixel-remove', function () {
		$(this).closest('.pixel-row').remove();
	});
</script>
