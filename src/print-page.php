<?php
declare(strict_types=1);

use Sso\Layerling\PrintQueue;

$e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
// The script replaces the UTC fallback with the local time of the browser.
$time = static fn(int $at): string => '<time datetime="' . gmdate('Y-m-d\TH:i:s\Z', $at) . '">' . gmdate('d.m.Y H:i', $at) . ' UTC</time>';
$person = static function (string $id) use ($policy): string {
    $classes = $policy->hasStudentRole($id) ? $policy->classes($id) : [];
    return $policy->name($id) . ($classes === [] ? '' : ' (' . implode(', ', $classes) . ')');
};
/** The picture links to the editor; without rights for the account it opens a view of this one file. */
$file = static function (array $job, bool $exists) use ($e, $accounts, $actor, $hasCad): void {
    $limited = !isset($accounts[$job['owner']]);
    $owner = $limited ? PrintQueue::scope($job) : $job['owner'];
    $store = ['_sso_owner' => $owner, 'path' => $limited ? '' : $job['path'], 'fileName' => $job['fileName']];
    $href = $hasCad
        ? '/cad.php?' . http_build_query(($owner === $actor ? [] : ['owner' => $owner]) + ($limited ? [] : ['druck' => $job['id']]))
        : '/store.php?' . http_build_query($store);
    $tag = $exists ? 'a' : 'span'; ?>
      <<?= $tag ?><?= $exists ? ' href="' . $e($href) . '"' : '' ?> data-print-open>
        <span class="sso-print-thumb"><?php if ($exists): ?><img src="<?= $e('/store.php?' . http_build_query($store + ['thumbnail' => '1'])) ?>" alt="" loading="lazy"><?php else: ?>Datei fehlt<?php endif; ?></span>
        <span class="sso-print-name sso-wrap"><?= $e($job['fileName']) ?></span>
      </<?= $tag ?>>
<?php };
$heading = $supervisor ? 'Druckwarteliste' : 'Zum Drucken einreichen';
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="sso-csrf" content="<?= $e($csrf) ?>">
  <title><?= $heading ?> · SSO Layerling</title>
  <link rel="stylesheet" href="/files.css">
  <script src="/druck.js" defer></script>
</head>
<body class="sso-page">
<?php require __DIR__ . '/page-header.php'; ?>
<main class="sso-content<?= $supervisor ? ' sso-print-wide' : '' ?>">
  <h1><?= $heading ?></h1>
  <noscript>Zum Einreichen und Bearbeiten ist JavaScript erforderlich.</noscript>
  <?php if ($supervisor): ?>
  <section class="sso-card" aria-labelledby="queue-heading">
    <h2 id="queue-heading" class="sso-visually-hidden">Eingereichte Dateien</h2>
    <p class="sso-status" id="queue-status" role="status"></p>
    <?php if ($queued === []): ?><p>Die Warteliste ist leer.</p><?php else: ?>
    <table class="sso-print-table" role="table" aria-labelledby="queue-heading">
      <thead role="rowgroup"><tr role="row">
        <th role="columnheader" scope="col" class="sso-print-move"><span class="sso-visually-hidden">Reihenfolge</span></th>
        <th role="columnheader" scope="col" class="sso-print-file">Datei</th>
        <th role="columnheader" scope="col" class="sso-print-person">Name (Klasse)</th>
        <th role="columnheader" scope="col" class="sso-print-state">Einreichung / Freigabe</th>
        <th role="columnheader" scope="col">Kommentar</th>
        <th role="columnheader" scope="col" class="sso-print-actions"><span class="sso-visually-hidden">Aktionen</span></th>
      </tr></thead>
      <tbody role="rowgroup">
        <?php foreach ($queued as $job): ?>
        <?php
        $revision = $queue->revision($job);
        $savedAt = $queue->savedAt($job);
        $approved = $job['status'] === 'approved';
        $changed = $approved ? $revision !== null && $revision !== $job['reviewed'] : $savedAt !== null && $savedAt > $job['created'];
        ?>
        <tr role="row" data-print-job="<?= $job['id'] ?>" data-version="<?= $job['version'] ?>" data-status="<?= $job['status'] ?>"
          data-revision="<?= $e($revision ?? '') ?>" data-name="<?= $e($job['fileName']) ?>" tabindex="-1">
          <td role="cell" class="sso-print-move"><button class="sso-button sso-print-handle" type="button" data-print-handle
            aria-label="<?= $e($job['fileName']) ?> verschieben: ziehen oder Pfeiltasten"><span aria-hidden="true">⠿</span></button></td>
          <td role="cell" class="sso-print-file"><?php $file($job, $revision !== null); ?></td>
          <td role="cell" class="sso-print-person sso-wrap"><?= $e($person($job['owner'])) ?>
            <?php if ($job['submitter'] !== $job['owner']): ?><p class="sso-print-note">eingereicht von <?= $e($policy->name($job['submitter'])) ?></p><?php endif; ?></td>
          <td role="cell" class="sso-print-state">
            <button class="sso-button sso-print-toggle" type="button" data-print-action="<?= $approved ? 'release' : 'approve' ?>"<?= !$approved && $revision === null ? ' disabled' : '' ?>
              title="<?= $approved ? 'Freigabe zurücknehmen: Die Datei wird wieder bearbeitbar.' : 'Freigeben: Die Datei wird für den Besitzer gesperrt.' ?>">
              <span class="sso-print-symbol" aria-hidden="true"><?= $approved ? '✓' : '?' ?></span>
              <span><?= $approved ? 'Freigegeben ' . $time($job['statusAt']) : 'Eingereicht ' . $time($job['created']) ?><span class="sso-visually-hidden">. <?= $approved ? 'Freigabe zurücknehmen' : 'Ungeprüft. Freigeben' ?></span></span>
            </button>
            <?php if ($revision === null): ?><p class="sso-print-note" data-print-hint="missing">Datei umbenannt, verschoben oder gelöscht</p>
            <?php elseif ($changed): ?><p class="sso-print-note" data-print-hint="changed"><?= $approved ? 'Nach der Freigabe' : 'Zuletzt' ?> gespeichert <?= $time($savedAt) ?></p><?php endif; ?>
          </td>
          <td role="cell" class="sso-print-comment"><label class="sso-field"><span class="sso-visually-hidden">Kommentar zu <?= $e($job['fileName']) ?></span>
            <textarea name="comment" rows="3" maxlength="<?= PrintQueue::COMMENT_MAX ?>" autocomplete="off"><?= $e($job['comment']) ?></textarea></label></td>
          <td role="cell" class="sso-print-actions">
            <button class="sso-button" type="button" data-print-action="finish" data-confirm="als fertig aus der Warteliste nehmen?">Fertig</button>
            <button class="sso-button" type="button" data-print-action="return" data-confirm="zurückgeben und aus der Warteliste nehmen? Der Kommentar bleibt für den Besitzer sichtbar.">Zurückgeben</button>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </section>
  <?php endif; ?>
  <details class="sso-card sso-print-submit"<?= $supervisor ? '' : ' open' ?>>
    <summary>Datei einreichen</summary>
    <form class="sso-form-fields" id="submit-print">
      <label class="sso-field">Konto
        <select name="owner" required>
          <?php foreach ($accounts as $account): ?>
          <?php if ($account['canWrite']): ?><option value="<?= $e($account['userId']) ?>"><?= $e($account['isSelf'] ? 'Eigenes Konto' : $person($account['userId'])) ?></option><?php endif; ?>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="sso-field">Datei <select data-print-files required disabled><option value="">Dateien werden geladen …</option></select></label>
      <p class="sso-field-help" data-files-note role="status"></p>
      <label class="sso-field">Kommentar (optional) <textarea name="comment" rows="3" maxlength="<?= PrintQueue::COMMENT_MAX ?>" aria-describedby="comment-help"></textarea></label>
      <p class="sso-field-help" id="comment-help">Nach dem Einreichen kann nur noch die Betreuung den Kommentar ändern. Ab der Freigabe ist die Datei gesperrt.</p>
      <button class="sso-button sso-button-primary" type="submit">Einreichen</button>
      <p class="sso-status" id="submit-status" role="status"></p>
    </form>
  </details>
  <?php if ($own !== []): ?>
  <section class="sso-card" aria-labelledby="own-heading">
    <h2 id="own-heading">Meine Einreichungen</h2>
    <ul class="sso-print-own" role="list">
      <?php foreach ($own as $job): ?>
      <li data-own-job="<?= $job['id'] ?>" data-status="<?= $job['status'] ?>">
        <?php $file($job, $queue->revision($job) !== null); ?>
        <div>
          <p><span class="sso-print-symbol" aria-hidden="true"><?= ['submitted' => '?', 'approved' => '✓', 'returned' => '↩', 'done' => '✓'][$job['status']] ?></span>
            <strong><?= PrintQueue::STATUSES[$job['status']] ?></strong></p>
          <p class="sso-print-note"><?php if ($job['owner'] !== $actor): ?><?= $e($person($job['owner'])) ?> · <?php endif; ?>eingereicht <?= $time($job['created']) ?><?php if ($job['statusAt'] !== $job['created'] && $job['status'] !== 'submitted'): ?> · Stand <?= $time($job['statusAt']) ?><?php endif; ?></p>
          <?php if ($job['status'] === 'approved'): ?><p class="sso-print-note">Die Datei ist bis zur Rückgabe oder Fertigstellung gesperrt.</p><?php endif; ?>
          <?php if ($job['comment'] !== ''): ?><p class="sso-instructions sso-wrap"><?= $e($job['comment']) ?></p><?php endif; ?>
        </div>
      </li>
      <?php endforeach; ?>
    </ul>
    <p class="sso-field-help">Fertige und zurückgegebene Einreichungen verschwinden nach 30 Tagen. Die Dateien bleiben erhalten.</p>
  </section>
  <?php endif; ?>
</main>
</body>
</html>
