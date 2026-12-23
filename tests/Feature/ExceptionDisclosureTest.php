<?php

it('forces debug off in production', function () {
    config(['app.debug' => true]);
    $this->app['env'] = 'production';

    (new \App\Providers\AppServiceProvider($this->app))->boot();

    expect(config('app.debug'))->toBeFalse();
});

it('does not enable telescope by default outside local', function () {
    expect(file_get_contents(config_path('telescope.php')))->toContain("=== 'local'");
});
