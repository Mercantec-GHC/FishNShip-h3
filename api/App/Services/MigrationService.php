<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use PDOException;

final class MigrationService
{
    private PDO $pdo;

    public function __construct()
    {
        try {
            $this->pdo = new PDO(
                "mysql:host={$_ENV['MYSQL_HOST']};charset=utf8mb4",
                $_ENV['MYSQL_USERNAME'],
                $_ENV['MYSQL_PASSWORD'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (PDOException $e) {
            echo json_encode($e->getMessage());
            exit();
        }
    }

    public function pending(): array
    {
        $db = $_ENV['MYSQL_DATABASE'];

        $exists = $this->pdo->query(
            "SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = " . $this->pdo->quote($db)
        )->fetch();

        $applied = [];
        if ($exists) {
            $this->pdo->exec("USE `$db`");
            
            $hasTable = $this->pdo->query("SHOW TABLES LIKE 'migrations'")->fetch();
            
            if($hasTable) {
                $applied = $this->pdo->query("SELECT migration FROM migrations")->fetchAll(PDO::FETCH_COLUMN);
            }
        }

        $files = array_map('basename', glob(dirname(__DIR__, 2).'/database/migrations/*.sql'));
        sort($files);

        return array_values(array_diff($files, $applied));
    }
    

    public function run(): array
    {
        $db = $_ENV['MYSQL_DATABASE'];

        $this->pdo->exec("CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET utf8mb4");
        $this->pdo->exec("USE `$db`");

        $ran = [];
        foreach($this->pending() as $file) {
            $sql = file_get_contents(dirname(__DIR__, 2). '/database/migrations/' . $file);
            $this->pdo->exec($sql);

            $stmt = $this->pdo->prepare("INSERT INTO migrations (migration) VALUES (?)");
            $stmt->execute([$file]);

            $ran[] = $file;
        }
        return $ran;
    }
}