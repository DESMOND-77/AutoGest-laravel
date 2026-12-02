<?php

use App\Domain\Finance\Models\Invoice;
use App\Domain\Scheduling\Models\LessonSession;
use App\Domain\Students\Models\Student;
use App\Domain\Tenancy\Models\Structure;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Spatie\Permission\Models\Role;

it('seeds a complete demo school', function () {
    $this->seed(DemoSeeder::class);

    $structure = Structure::firstWhere('email', 'contact@demo.test');

    expect($structure)->not->toBeNull()
        ->and(User::withoutGlobalScopes()->where('email', 'superadmin@demo.test')->value('structure_id'))->toBeNull()
        ->and(User::withoutGlobalScopes()->where('email', 'admin@demo.test')->first()->hasRole('admin'))->toBeTrue()
        ->and(Student::count())->toBe(20)
        ->and(Invoice::count())->toBeGreaterThan(10)
        ->and(LessonSession::count())->toBeGreaterThan(50);
});

it('seeds roles without creating demo users by default', function () {
    $this->seed(DatabaseSeeder::class);
    expect(Role::query()->count())->toBe(4);
    expect(User::withoutGlobalScopes()->count())->toBe(0);
});

it('refuses to load demo credentials in production', function () {
    $original = $this->app['env'];
    $this->app['env'] = 'production';
    try {
        expect(fn () => $this->seed(DemoSeeder::class))->toThrow(RuntimeException::class);
        expect(User::withoutGlobalScopes()->count())->toBe(0);
    } finally {
        $this->app['env'] = $original;
    }
});
