<?php

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// The copy button under an Ask AI code block is front-end only and the repo has no Vue or
// browser test setup, so its logic (createCodeCopier) is tested in node on fake elements.
it('copies a code block as written and keeps the answer, focus and scroll in place', function () {
    if ((new ExecutableFinder)->find('node') === null) {
        $this->markTestSkipped('Needs node.');
    }

    $process = new Process(['node', '--no-warnings', '--test', dirname(__DIR__).'/js/code-copy.test.mjs']);
    $process->setTimeout(120);
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput());
});
