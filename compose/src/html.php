<?php

declare(strict_types=1);

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

?>
<!doctype html>
<html lang="en">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MarkoLens · Template coverage</title>
<style>
    body { font: 16px/1.5 system-ui, sans-serif; color: #172635; max-width: 70rem; margin: 3rem auto; padding: 0 1rem }
    header { border-bottom: 1px solid #d5dee6; margin-bottom: 2rem }
    h1 { font-size: 1.7rem; margin: .25rem 0 }
    h2 { font-size: 1rem; overflow-wrap: anywhere }
    section { margin-bottom: 2rem }
    div { border: 1px solid #d5dee6; border-radius: .4rem; overflow: auto }
    table { border-collapse: collapse; width: 100%; font: 14px/1.7 monospace; white-space: pre }
    th, td { padding: .1rem .7rem }
    th { width: 3em; font-weight: normal; text-align: right; color: #475b70; border-right: 1px solid #d5dee6 }
    .covered { background: #e0f6e8 }
    .missed { background: #ffe4df }
</style>
<header>
    <strong>MarkoLens</strong>
    <h1>Template coverage</h1>
    <p><?= $totals['covered'] ?> / <?= $totals['total'] ?> executable lines covered</p>
    <p>Each row shows the line number, execution count and source. A blank count means unmeasured.</p>
</header>
<?php foreach ($files as $path => $file): ?>
<section>
    <h2><?= escape($path) ?></h2>
    <div><table>
    <?php foreach ($sources[$path] as $index => $source):
        $hits = $file['lines'][$index + 1] ?? null;
        $status = $hits === null ? '' : ($hits > 0 ? 'covered' : 'missed');
    ?>
        <tr class="<?= $status ?>"><th scope="row"><?= $index + 1 ?></th><th><?= $hits ?></th><td><?= escape($source) ?></td></tr>
    <?php endforeach ?>
    </table></div>
</section>
<?php endforeach ?>
</html>
