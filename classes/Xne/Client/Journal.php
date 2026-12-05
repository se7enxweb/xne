<?php
declare(strict_types=1);

namespace Xne\Client;

use Xne\Fs;

/**
 * Journal: the steps of one run with their state, written after every change (journal.json in the backup folder), so
 * a run that died can be read back: which step was running, which were done, how long each took.
 */
final class Journal
{
    /** @var string */
    private $file;
    /** @var array{steps: list<array<string,mixed>>} */
    private $data;

    public function __construct(string $file)
    {
        $this->file = $file;
        $this->data = is_file($file) ? Fs::readJson($file) + ['steps' => []] : ['steps' => []];
    }

    public function begin(string $key): void
    {
        $this->data['steps'][] = ['key' => $key, 'state' => 'running', 'started' => date('c'), 't0' => microtime(true)];
        $this->write();
    }

    /** @param array<string,mixed> $detail */
    public function done(string $key, array $detail = []): void
    {
        for ($i = count($this->data['steps']) - 1; $i >= 0; $i--) {
            if ($this->data['steps'][$i]['key'] === $key && $this->data['steps'][$i]['state'] === 'running') {
                $s = $this->data['steps'][$i];
                $s['state'] = 'done';
                $s['ended'] = date('c');
                $s['seconds'] = round(microtime(true) - (float) $s['t0'], 2);
                unset($s['t0']);
                if ($detail !== []) {
                    $s['detail'] = $detail;
                }
                $this->data['steps'][$i] = $s;
                $this->write();
                return;
            }
        }
    }

    public function isDone(string $key): bool
    {
        foreach ($this->data['steps'] as $s) {
            if ($s['key'] === $key && $s['state'] === 'done') {
                return true;
            }
        }
        return false;
    }

    /** @return list<array<string,mixed>> */
    public function steps(): array
    {
        return $this->data['steps'];
    }

    private function write(): void
    {
        Fs::writeJson($this->file, $this->data, 0600);
    }
}
