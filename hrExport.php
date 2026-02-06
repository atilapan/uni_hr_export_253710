<?php
declare(strict_types=1);

$messages = [];
$xmlFilePath = __DIR__ . '/hr_export.xml';

// Настройки за връзка с БД
$databaseHost = 'CHANGE_ME';
$databaseName = 'CHANGE_ME';
$databaseUser = 'CHANGE_ME';
$databasePassword = 'CHANGE_ME';
$databaseCharset = 'utf8mb4';

$dataSourceName = "mysql:host={$databaseHost};dbname={$databaseName};charset={$databaseCharset}";

try {
    $databaseConnection = new PDO(
        $dataSourceName,
        $databaseUser,
        $databasePassword,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );
} catch (PDOException $exception) {
    $messages[] = "Грешка при връзка с базата: " . $exception->getMessage();
    return;
}

$statement = $databaseConnection->query("SHOW TABLES");
$tables = $statement->fetchAll(PDO::FETCH_COLUMN);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $tableName = $_POST['tableName'];
    $rowsLimit = max(1, (int)$_POST['rowsLimit']);

    if(empty($tableName) || empty($rowsLimit)) {
        $messages[] = "Моля, попълнете всички полета.";
    }

    if($rowsLimit < 1) {
        $messages[] = "Минималният брой записи е 1.";
    }

    if(!in_array($tableName, $tables))
    {
        $messages[] = "Таблицата не е намерена.";
    }

    if (empty($messages)) {

        // Извличане на първичният ключ за избраната таблица
        $query = "SHOW KEYS FROM {$tableName} WHERE Key_name = 'PRIMARY'";
        $statement = $databaseConnection->query($query);
        $primaryKey = $statement->fetch();

        if (!$primaryKey) {
            $messages[] = "Таблицата няма първичен ключ.";
            return;
        }

        $primaryKeyColumn = $primaryKey['Column_name'];
    
        // Извличане на записите от избраната таблица
        $statement = $databaseConnection->prepare("
            SELECT *
            FROM {$tableName}
            ORDER BY {$primaryKeyColumn} ASC
            LIMIT {$rowsLimit}
        ");

        $statement->execute();
        $records = $statement->fetchAll();

        if (!$records) {
            $messages[] = "Няма върнати записи.";
        } else {
            $columns = array_keys($records[0]);

            // Изчисляване на контролните стойности
            $rowCount = count($records);
            $columnCount = count($columns);
            $ids = array_map(
                function ($row) use ($primaryKeyColumn) {
                    return isset($row[$primaryKeyColumn]) ? (int)$row[$primaryKeyColumn] : null;
                },
                $records
            );
            $ids = array_filter($ids, fn($id) => $id !== null);

            $minId = min($ids);
            $maxId = max($ids);

            $checksum = array_sum($ids);

            foreach ($records as $record) {
                foreach ($columns as $columnName) {
                    if ($columnName === $primaryKeyColumn) {
                        continue;
                    }
                    if ($record[$columnName] !== null) {
                        $checksum += strlen((string)$record[$columnName]);
                    }
                }
            }

            // Генериране на XML
            $domImplementation = new DOMImplementation();
            $documentType = $domImplementation->createDocumentType(
                'hrExport',
                '',
                strtolower("hr_export_{$tableName}.dtd")
            );

            $xmlDocument = $domImplementation->createDocument('', '', $documentType);
            $xmlDocument->encoding = 'UTF-8';
            $xmlDocument->formatOutput = true;

            $rootElement = $xmlDocument->createElement('hrExport');
            $rootElement->setAttribute('table', $tableName);
            $rootElement->setAttribute('exportedAt', date(DATE_ATOM));
            $xmlDocument->appendChild($rootElement);

            $rowsElement = $xmlDocument->createElement('rows');
            $rootElement->appendChild($rowsElement);

            foreach ($records as $record) {
                $rowElement = $xmlDocument->createElement('row');

                foreach ($columns as $columnName) {
                    $columnElement = $xmlDocument->createElement($columnName);
                    $columnElement->appendChild(
                        $xmlDocument->createTextNode(
                            (string)($record[$columnName] ?? '')
                        )
                    );
                    $rowElement->appendChild($columnElement);
                }

                $rowsElement->appendChild($rowElement);
            }

            $controlElement = $xmlDocument->createElement('control');
            $rootElement->appendChild($controlElement);

            $controlElement->appendChild($xmlDocument->createElement('rowCount', (string)$rowCount));
            $controlElement->appendChild($xmlDocument->createElement('columnCount', (string)$columnCount));
            $controlElement->appendChild($xmlDocument->createElement('minId', (string)$minId));
            $controlElement->appendChild($xmlDocument->createElement('maxId', (string)$maxId));
            $controlElement->appendChild($xmlDocument->createElement('checksum', (string)$checksum));

            $xmlDocument->save($xmlFilePath);
            $messages[] = "XML файлът е създаден успешно.";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="bg">
    <head>
        <meta charset="UTF-8">
        <title>HR XML Export</title>
        <style>
            body {
                font-family: Arial, sans-serif;
                background: #f4f6f8;
                padding: 40px;
            }

            .container {
                max-width: 700px;
                margin: auto;
                background: white;
                padding: 30px;
                border-radius: 6px;
                box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            }

            h1 {
                margin-top: 0;
            }

            button, select, input {
                padding: 12px 20px;
                font-size: 16px;
                cursor: pointer;
            }

            .message {
                margin-top: 15px;
                padding: 10px;
                border-radius: 4px;
                background: #eef;
            }

            a {
                display: inline-block;
                margin-top: 15px;
            }

            form { 
                display: flex;
                flex-direction: column;
                gap: 10px;
            }
        </style>
    </head>
    <body>
        <div class="container">
            <h1>HR XML Export</h1>

            <form method="post">
                <label for="rowsLimit">Таблица:</label>
                <select name="tableName" required>
                    <option value="">Изберете таблица</option>
                    <?php foreach ($tables as $table): ?>
                        <option value="<?= $table ?>" <?= (isset($tableName) && $tableName == $table) ? 'selected' : '' ?>><?= $table ?></option>
                    <?php endforeach; ?>
                </select>

                <label for="rowsLimit">Максимален брой записи:</label>
                <input type="number" name="rowsLimit" placeholder="10" value="<?= $rowsLimit ?? 10 ?>" required>
                
                <button type="submit">Генерирай XML файл</button>
            </form>

            <?php foreach ($messages as $message): ?>
                <div class="message"><?= htmlspecialchars($message) ?></div>
            <?php endforeach; ?>

            <?php if (file_exists($xmlFilePath)): ?>
                <a href="hr_export.xml" download="hr_export.xml">Изтегли последно генерираният hr_export.xml</a>
            <?php endif; ?>

            <hr>
            
            <a href="hr_export_countries.dtd" download="dtd/hr_export_countries.dtd">Изтегли hr_export_countries.dtd</a> <br>
            <a href="hr_export_departments.dtd" download="dtd/hr_export_departments.dtd">Изтегли hr_export_departments.dtd</a> <br>
            <a href="hr_export_employees.dtd" download="dtd/hr_export_employees.dtd">Изтегли hr_export_employees.dtd</a> <br>
            <a href="hr_export_job_history.dtd" download="dtd/hr_export_job_history.dtd">Изтегли hr_export_job_history.dtd</a> <br>
            <a href="hr_export_jobs.dtd" download="dtd/hr_export_jobs.dtd">Изтегли hr_export_jobs.dtd</a> <br>
            <a href="hr_export_locations.dtd" download="dtd/hr_export_locations.dtd">Изтегли hr_export_locations.dtd</a> <br>
            <a href="hr_export_regions.dtd" download="dtd/hr_export_regions.dtd">Изтегли hr_export_regions.dtd</a>

        </div>
    </body>
</html>
