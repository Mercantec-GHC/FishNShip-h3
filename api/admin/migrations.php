<?php
    $pending = $migration->pending();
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
                        <h1 class="card-title mb-3 text-center">Database needs updating</h1>
                        <p class="text-muted text-center">
                            The following migrations have not been applied yet:
                        </p>

                        <ul class="list-group mb-4">
                            <?php foreach ($pending as $p): ?>
                                <li class="list-group-item"><?= htmlspecialchars($p) ?></li>
                            <?php endforeach; ?>
                        </ul>

                        <form method="post">
                            <button type="submit" class="btn btn-primary w-100">Update database</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>