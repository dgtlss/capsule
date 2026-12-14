<?php

namespace Dgtlss\Capsule\Commands;

use Illuminate\Console\Command;

class KeyGenerateCommand extends Command
{
    protected $signature = 'capsule:key:generate
        {--output= : Create a new private local key file}
        {--show : Print the secret to standard output instead}';

    protected $description = 'Generate a 256-bit Capsule encryption key without changing application configuration';

    public function handle(): int
    {
        $path = $this->option('output');
        $key = 'base64:' . base64_encode(random_bytes(32));
        if ($this->option('show') && $path === null) {
            $this->line($key);
            return self::SUCCESS;
        }
        if ($path === null && $this->input->isInteractive()) {
            $path = $this->ask('New private key file path outside your backup sources');
        }
        if ($this->option('show') || !is_string($path) || $path === '' || str_contains($path, '://')
            || str_contains($path, "\0") || is_link($path)) {
            $this->error('Specify a new local file with --output or use --show alone.');
            return self::FAILURE;
        }

        $mask = umask(0077);
        try {
            $file = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            $this->error('Cannot create the key file. Existing files are never overwritten.');
            return self::FAILURE;
        }
        $complete = false;
        try {
            $line = $key . "\n";
            $complete = (fstat($file)['mode'] & 0777) === 0600
                && @fwrite($file, $line) === strlen($line) && fflush($file);
        } finally {
            fclose($file);
            if (!$complete) {
                @unlink($path);
            }
        }
        if (!$complete) {
            $this->error('Cannot write the key file.');
            return self::FAILURE;
        }
        $this->info('Key saved. Store a separate recovery copy and set CAPSULE_ENCRYPTION_KEY to the full line.');
        return self::SUCCESS;
    }
}
