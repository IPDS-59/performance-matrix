<?php

it('keeps only the newest release zips', function () {
    $dir = sys_get_temp_dir().'/zips-'.uniqid();
    mkdir($dir);
    $names = ['matriks-kinerja_20261201_073758.zip', 'matriks-kinerja_20261213_150357.zip', 'matriks-kinerja_20261216_042537.zip', 'matriks-kinerja_20261216_061214.zip'];
    foreach ($names as $name) {
        file_put_contents("$dir/$name", 'x');
    }

    $this->artisan('kinetik:prune-release-zips', ['--path' => $dir])->assertSuccessful();

    expect(array_map('basename', glob("$dir/*.zip")))->toBe([$names[2], $names[3]]);

    array_map('unlink', glob("$dir/*.zip"));
    rmdir($dir);
});
