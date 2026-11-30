<?php $eventFiles=$detailEvidenceByHistory[(int)($item['id']??0)]??[]; ?>
<?php if ($eventFiles): ?>
<div class="mt-3">
  <h3 class="h6">Officer Supporting Evidence</h3>
  <div class="scd-files">
    <?php foreach ($eventFiles as $file):
      $download=url($detailAttachmentUrl.'?id='.(int)$file['id']);
      $inline=$download.'&view=inline';
      $isImage=in_array($file['mime_type'],['image/jpeg','image/png','image/gif','image/webp'],true);
    ?>
      <div class="scd-file <?= $isImage?'scd-file-with-image':'' ?>">
        <?php if ($isImage): ?>
          <a href="<?= e($inline) ?>" target="_blank" rel="noopener" class="scd-file-preview-wrap" title="View full image"><img class="scd-file-thumb" loading="lazy" src="<?= e($inline) ?>" alt="<?= e($file['original_name']) ?>"></a>
        <?php else: ?><span class="scd-file-icon"><i class="bi bi-file-earmark-text"></i></span><?php endif; ?>
        <div class="scd-file-text"><a href="<?= e($download) ?>"><strong><?= e($file['original_name']) ?></strong></a><small><?= e($detailFileSize($file['file_size'])) ?><?= $detailIsStaff&&!$file['public']?' · Staff only':'' ?></small></div>
        <a class="scd-file-download" href="<?= e($download) ?>" title="Download"><i class="bi bi-download"></i></a>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>
