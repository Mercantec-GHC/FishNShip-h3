<?php
    $response = [];
    $success = true;

    try {
        $response = $migration->run();
    } catch (Throwable $e) {
        http_response_code(500);
        $success = false;
        $response = [$e->getMessage()];
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>FishNShip API - Update database</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.0.2/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-EVSTQN3/azprG1Anm3QDgpJLIm9Nao0Yz1ztcQTwFspd3yD65VohhpuuCOmLASjC" crossorigin="anonymous">
</head>
<style>
.icon {
    display: inline-block;
    width: 24px;
    height: 24px;
    flex-shrink: 0;
    background-color: currentColor;
    -webkit-mask: var(--icon) center / contain no-repeat;
    mask: var(--icon) center / contain no-repeat;
}
</style>
<body class="bg-light">
    <div class="container py-5">
        <div class="row justify-content-center">
            <div class="col-md-8 col-lg-6">
                <div class="card shadow-sm">
                    <div class="card-body p-4">
                        <h1 class="card-title mb-3 text-center">
                            <?= $success ? 'Done' : 'Something went wrong' ?>
                        </h1>
                        <p class="text-muted text-center">
                            <?= $success
                                ? 'Applied the following migrations:'
                                : 'An error occurred while applying migrations:' ?>
                        </p>
                        <ul class="list-group mb-4">
                            <?php foreach ($response as $item): ?>
                                <li class="list-group-item <?= $success ? 'list-group-item-success' : 'list-group-item-danger' ?> d-flex align-items-center">
                                    <span class="icon text-success me-2" style="--icon:url('admin/images/<?= $success ? 'check.svg' : 'error.svg' ?>')"></span>
                                    <div>
                                        <?= htmlspecialchars($item, ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                        <a class="btn btn-primary w-100" href="">
                            <?= $success ? 'Reload' : 'Try again' ?>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>