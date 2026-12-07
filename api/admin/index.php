<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>FishNShip API - Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
</head>
<body class="bg-light">
    <div class="container py-5">
        <div class="row justify-content-center">
            <div class="col-md-8 col-lg-6">
                <div class="card shadow-sm">
                    <div class="card-body p-4">
                        <h1 class="card-title mb-3 text-center">API overview</h1>

                        <ul class="list-group mb-4">
                            <hr>
                            <div class="accordion accordion-flush" id="accordionFlush">
                            <?php
                            $index = 0;
                            foreach ($api->displayRoutes as $route) {
                                $index++;

                                $method = $route['method'];
                                $url = $route['path'];
                                $description = $route['description'];

                                $methodColors = [
                                    'GET'    => 'primary',
                                    'POST'   => 'success',
                                    'PUT'    => 'warning',
                                    'PATCH'  => 'info',
                                    'DELETE' => 'danger'
                                ];

                                $color = $methodColors[$method] ?? 'secondary';

                                if($url === "/") {
                                    continue;
                                }
                            
                                ?>
                                    <div class="accordion-item">
                                        <h2 class="accordion-header" id="flush-heading<?= $index ?>">
                                            <button class="accordion-button collapsed" type="button"
                                                    data-bs-toggle="collapse"
                                                    data-bs-target="#flush-collapse<?= $index ?>"
                                                    aria-expanded="false"
                                                    aria-controls="flush-collapse<?= $index ?>">

                                                <span class="badge bg-<?= $color ?> me-3 px-3 py-2">
                                                    <?= htmlspecialchars($method) ?>
                                                </span>

                                                <?= htmlspecialchars($url) ?>

                                            </button>
                                        </h2>

                                        <div id="flush-collapse<?= $index ?>"
                                            class="accordion-collapse collapse"
                                            aria-labelledby="flush-heading<?= $index ?>"
                                            data-bs-parent="#accordionFlush">

                                            <div class="accordion-body">
                                                <?= htmlspecialchars($description) ?>
                                            </div>
                                        </div>
                                    </div>
                                <?php
                            }
                            ?>
                            </div>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
</body>
</html>