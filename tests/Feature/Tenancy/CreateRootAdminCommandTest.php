<?php

use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

test('the command provisions a root admin with a hidden password', function () {
    $this->artisan('platform:root-admin', ['email' => 'root@abrasil.test', '--name' => 'Root Admin'])
        ->expectsQuestion('Senha (mínimo 8 caracteres)', 'senha-muito-segura-123')
        ->expectsOutput('RootAdmin criado.')
        ->assertSuccessful();

    $root = User::query()->where('email', 'root@abrasil.test')->firstOrFail();

    expect($root->is_root_admin)->toBeTrue()
        ->and($root->status)->toBe(UserStatus::Active)
        ->and(Hash::check('senha-muito-segura-123', $root->password))->toBeTrue()
        ->and($root->isRootAdmin())->toBeTrue();
});

test('a root admin created by the command opens the console at once: there is no e-mail confirmation', function () {
    $this->artisan('platform:root-admin', ['email' => 'root.novo@abrasil.test', '--name' => 'Root Novo'])
        ->expectsQuestion('Senha (mínimo 8 caracteres)', 'senha-muito-segura-123')
        ->assertSuccessful();

    $root = User::query()->where('email', 'root.novo@abrasil.test')->firstOrFail();

    $this->actingAs($root)->get('/rootadmin')->assertOk();
});

test('a user without a confirmed e-mail promoted by the command opens the console', function () {
    $user = User::factory()->unverified()->create(['email' => 'pendente@abrasil.test']);

    $this->artisan('platform:root-admin', ['email' => 'pendente@abrasil.test'])->assertSuccessful();

    $this->actingAs($user->fresh())->get('/rootadmin')->assertOk();
});

test('the command also answers to rootadmin:create', function () {
    $this->artisan('rootadmin:create', ['email' => 'alias@abrasil.test', '--name' => 'Root Alias'])
        ->expectsQuestion('Senha (mínimo 8 caracteres)', 'senha-muito-segura-123')
        ->expectsOutput('RootAdmin criado.')
        ->assertSuccessful();

    expect(User::query()->where('email', 'alias@abrasil.test')->sole()->isRootAdmin())->toBeTrue();
});

test('the command never writes the password to the audit log', function () {
    $this->artisan('platform:root-admin', ['email' => 'root2@abrasil.test', '--name' => 'Root'])
        ->expectsQuestion('Senha (mínimo 8 caracteres)', 'senha-muito-segura-123')
        ->assertSuccessful();

    expect(json_encode(AuditLog::query()->get()->toArray()))->not->toContain('senha-muito-segura-123');
    expect(AuditLog::query()->value('action'))->toBe('platform.root_admin_provisioned');
});

test('the command promotes an existing user without changing the password', function () {
    $user = User::factory()->create(['email' => 'existente@abrasil.test']);
    $passwordBefore = $user->password;

    $this->artisan('platform:root-admin', ['email' => 'existente@abrasil.test'])
        ->assertSuccessful();

    expect($user->fresh()->is_root_admin)->toBeTrue()
        ->and($user->fresh()->password)->toBe($passwordBefore);
});

test('the command rejects a weak password', function () {
    $this->artisan('platform:root-admin', ['email' => 'fraco@abrasil.test', '--name' => 'Fraco'])
        ->expectsQuestion('Senha (mínimo 8 caracteres)', 'curta')
        ->expectsOutput('Nome ou senha inválidos. Informe um nome e uma senha de ao menos 8 caracteres.')
        ->assertFailed();

    expect(User::query()->where('email', 'fraco@abrasil.test')->exists())->toBeFalse();
});

test('the command refuses to run without an interactive terminal', function () {
    $this->artisan('platform:root-admin', ['email' => 'nao@abrasil.test', '--no-interaction' => true])
        ->assertFailed();

    expect(User::query()->where('email', 'nao@abrasil.test')->exists())->toBeFalse();
});

test('the command provisions a root admin without a terminal from an environment variable', function () {
    putenv('TEST_ROOT_ADMIN_PASSWORD=senha-muito-segura-456');

    try {
        $this->artisan('platform:root-admin', [
            'email' => 'ci-root@abrasil.test',
            '--name' => 'Root CI',
            '--password-env' => 'TEST_ROOT_ADMIN_PASSWORD',
            '--no-interaction' => true,
        ])->assertSuccessful();
    } finally {
        putenv('TEST_ROOT_ADMIN_PASSWORD');
    }

    $root = User::query()->where('email', 'ci-root@abrasil.test')->firstOrFail();

    expect($root->is_root_admin)->toBeTrue()
        ->and(Hash::check('senha-muito-segura-456', $root->password))->toBeTrue()
        ->and(json_encode(AuditLog::query()->get()->toArray()))->not->toContain('senha-muito-segura-456');
});

test('an empty or missing environment variable is refused without creating anything', function () {
    putenv('TEST_EMPTY_ROOT_PASSWORD=');

    try {
        $this->artisan('platform:root-admin', [
            'email' => 'vazio@abrasil.test',
            '--name' => 'Vazio',
            '--password-env' => 'TEST_EMPTY_ROOT_PASSWORD',
            '--no-interaction' => true,
        ])->assertFailed();
    } finally {
        putenv('TEST_EMPTY_ROOT_PASSWORD');
    }

    expect(User::query()->where('email', 'vazio@abrasil.test')->exists())->toBeFalse();
});

test('a password shorter than the minimum is refused in non-interactive mode', function () {
    putenv('TEST_SHORT_ROOT_PASSWORD=curta');

    try {
        $this->artisan('platform:root-admin', [
            'email' => 'curta@abrasil.test',
            '--name' => 'Curta',
            '--password-env' => 'TEST_SHORT_ROOT_PASSWORD',
            '--no-interaction' => true,
        ])->assertFailed();
    } finally {
        putenv('TEST_SHORT_ROOT_PASSWORD');
    }

    expect(User::query()->where('email', 'curta@abrasil.test')->exists())->toBeFalse();
});

test('the command asks for the e-mail when it is omitted in an interactive terminal', function () {
    $this->artisan('platform:root-admin', ['--name' => 'Root Prompt'])
        ->expectsQuestion('E-mail do administrador da plataforma', 'prompt@abrasil.test')
        ->expectsQuestion('Senha (mínimo 8 caracteres)', 'senha-muito-segura-789')
        ->expectsOutput('RootAdmin criado.')
        ->assertSuccessful();

    expect(User::query()->where('email', 'prompt@abrasil.test')->value('is_root_admin'))->toBeTrue();
});

test('the command fails without an e-mail when there is no interactive terminal', function () {
    $this->artisan('platform:root-admin', ['--no-interaction' => true])
        ->expectsOutput('Informe o e-mail: php artisan platform:root-admin {email}')
        ->assertFailed();
});
