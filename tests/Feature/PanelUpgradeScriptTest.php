<?php

use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

// serveros-panel upgrade, run against a stand-in for docker: REGISTRY lists
// the images that can be pulled, HERE the ones already on the server.

beforeEach(function () {
    $this->install = sys_get_temp_dir().'/serveros-upgrade-'.bin2hex(random_bytes(5));
    File::makeDirectory("{$this->install}/bin", recursive: true);
    File::put("{$this->install}/compose.yaml", "name: serveros\n");
    File::put("{$this->install}/.env", "SERVEROS_IMAGE=serveros/panel:3.11.0\nDB_PASSWORD=fake-password\n");

    // Its own copy of the script, kept away from /usr/local/bin and /etc/cron.d.
    File::put("{$this->install}/serveros-panel", str_replace(
        ['/usr/local/bin/serveros-panel', '/etc/cron.d/serveros-panel'],
        ["{$this->install}/installed", "{$this->install}/cron"],
        File::get(base_path('docker/self-hosted/serveros-panel')),
    ));

    File::put("{$this->install}/bin/docker", <<<'SH'
    #!/usr/bin/env bash
    has() { case " $1 " in *" $2 "*) return 0 ;; *) return 1 ;; esac; }
    case "$1" in
        pull) has "$REGISTRY" "${@: -1}" ;;
        image) has "$HERE" "${@: -1}" ;;
        compose)
            shift 3
            case "$*" in
                pull) [ -z "$OTHERS_DOWN" ] && has "$REGISTRY" "${SERVEROS_IMAGE:-$(sed -n 's/^SERVEROS_IMAGE=//p' .env)}" ;;
            esac ;;
    esac
    SH);
    chmod("{$this->install}/bin/docker", 0755);
});

afterEach(fn () => File::deleteDirectory($this->install));

function upgradeTo(string $version, string $registry = '', string $here = '', bool $othersDown = false): ProcessResult
{
    $install = test()->install;

    return Process::env([
        'PATH' => "{$install}/bin:".getenv('PATH'),
        'SERVEROS_DIR' => $install,
        'SERVEROS_IMAGE' => false,
        'REGISTRY' => $registry,
        'HERE' => $here,
        'OTHERS_DOWN' => $othersDown ? '1' : '',
    ])->run(['bash', "{$install}/serveros-panel", 'upgrade', $version]);
}

test('an upgrade pulls the new image and names it in .env', function () {
    $result = upgradeTo('3.12.0', registry: 'serveros/panel:3.12.0');

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($result->output())->not->toContain('already here')
        ->and(File::get("{$this->install}/.env"))->toContain('SERVEROS_IMAGE=serveros/panel:3.12.0');
});

test('an upgrade to an image built on the server uses the one already here', function () {
    $result = upgradeTo('3.12.0', here: 'serveros/panel:3.12.0');

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($result->output())->toContain('couldn\'t pull serveros/panel:3.12.0: using the one already here.')
        ->and(File::get("{$this->install}/.env"))->toContain('SERVEROS_IMAGE=serveros/panel:3.12.0');
});

test('an upgrade to an image that is nowhere stops and leaves .env as it was', function () {
    $env = File::get("{$this->install}/.env");
    $result = upgradeTo('3.12.0', here: 'serveros/panel:3.11.0');

    expect($result->failed())->toBeTrue()
        ->and($result->errorOutput())->toContain('there\'s no image by that name here')
        ->and(File::get("{$this->install}/.env"))->toBe($env);
});

test('an upgrade stops when an image other than the panel’s can’t be pulled', function () {
    $env = File::get("{$this->install}/.env");
    $result = upgradeTo('3.12.0', registry: 'serveros/panel:3.12.0', othersDown: true);

    expect($result->failed())->toBeTrue()
        ->and($result->errorOutput())->toContain('couldn\'t pull every image')
        ->and(File::get("{$this->install}/.env"))->toBe($env);
});
