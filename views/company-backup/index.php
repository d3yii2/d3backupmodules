<?php

use yii\helpers\Html;

/**
 * Full company backup index.html (CompanyBackup)
 *
 * @var string $companyName
 * @var int $sysCompanyId
 * @var array $componentRecords [componentClass => records count]
 * @var array $sqlStats [table => rows]
 * @var array $sqlErrors [table => message]
 * @var int $filesCount
 * @var array $missingFiles files not on the disk [d3files.id => has a not deleted link]
 */
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Uzņēmuma datu backups</title>
    <style>
        body { font-family: Helvetica Neue, Helvetica, Arial, sans-serif; }
        table { border-collapse: collapse; margin-bottom: 20px; }
        th { color: #fff; background-color: #777; }
        td, th { padding: 5px 10px; text-align: left; }
        tbody tr:nth-child(odd) td { background-color: #ecedef; }
        .error { color: #b00; }
    </style>
</head>
<body>
<h2>"<?= Html::encode($companyName) ?>" (id=<?= $sysCompanyId ?>) datu backups</h2>
<p>Izveidots: <?= date('d.m.Y H:i') ?>. Faili: <?= $filesCount ?> (mapē d3files/). Dati: data.sql</p>
<?php if ($missingFiles) { ?>
    <p class="error">Faili, kuru nav diskā: <?= count($missingFiles) ?>, no tiem ar nedzēstu piesaisti:
        <?= count(array_filter($missingFiles)) ?> (d3files.id: <?= Html::encode(implode(', ', array_keys(array_filter($missingFiles)))) ?>)</p>
<?php } ?>

<table>
    <thead><tr><th>Komponente</th><th>Ieraksti</th></tr></thead>
    <tbody>
    <?php foreach ($componentRecords as $class => $count) { ?>
        <tr><td><?= Html::encode($class) ?></td><td><?= $count ?></td></tr>
    <?php } ?>
    </tbody>
</table>

<table>
    <thead><tr><th>Tabula</th><th>Rindas</th></tr></thead>
    <tbody>
    <?php foreach ($sqlStats as $table => $rows) { ?>
        <tr>
            <td><?= Html::encode($table) ?></td>
            <td><?= $rows ?><?php if (isset($sqlErrors[$table])) { ?>
                    <span class="error"><?= Html::encode($sqlErrors[$table]) ?></span><?php } ?></td>
        </tr>
    <?php } ?>
    </tbody>
</table>
</body>
</html>
