<?php
    $response = null;
    try {
        $response = $migration->run();
    } catch (Throwable $e) {
        http_response_code(500);
        $response = [htmlspecialchars($e->getMessage())];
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
<body class="bg-light">
    <div class="container py-5">
        <div class="row justify-content-center">
            <div class="col-md-8 col-lg-6">
                <div class="card shadow-sm">
                    <div class="card-body p-4">
                        <h1 class="card-title mb-3 text-center">Done</h1>
                        <p class="text-muted text-center">
                            Applied the following migrations:
                        </p>

                        <ul class="list-group mb-4">
                            <?php foreach ($response as $item): ?>
                                <div class="alert alert-success d-flex align-items-center" role="alert">
                                    <img src="admin/images/check.svg" width="24" height="24" class="bi flex-shrink-0 me-2">                                 
                                <div>
                                    <?= htmlspecialchars($item) ?>
                                </div>
                                </div>
                            <?php endforeach;?>
                        </ul>
                        
                        <a class="btn btn-primary w-100" href=''>Reload</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>