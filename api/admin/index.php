<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>FishNShip API - Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.0.2/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-EVSTQN3/azprG1Anm3QDgpJLIm9Nao0Yz1ztcQTwFspd3yD65VohhpuuCOmLASjC" crossorigin="anonymous">
</head>
<body class="bg-light">
    <div class="container py-5">
        <div class="row justify-content-center">
            <div class="col-md-8 col-lg-6">
                <div class="card shadow-sm">
                    <div class="card-body p-4">
                        <h1 class="card-title mb-3 text-center">API overview</h1>

                        <ul class="list-group mb-4">
                            <?php 
                            foreach ($api->routes as $method => $routes) {
                                echo "<hr>";
                                foreach ($routes as $url => $callback) {

                                    $url = trim($url, '#');
                                    $url = str_replace(['^', '$'], '', $url);

                                    if($url === "/") {
                                        continue;
                                    }

                                    echo "$method - $url<br>";
                                }
                            }
                            ?>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>