<?php

declare(strict_types=1);

use AgentCms\Core\StaticPublish\RemoteFiles;

/** 本物の `SftpRemote` を包み、操作の直前に合図を出す。操作そのものは変えない */
final class SteppingRemote implements RemoteFiles
{
    public int $count = 0;

    /** @var list<array{name: string, bytes: int}> */
    public array $log = [];

    /** @param Closure(int): void $before */
    public function __construct(private readonly RemoteFiles $inner, private readonly Closure $before) {}

    private function step(string $name, int $bytes = 0): void
    {
        $this->log[] = ['name' => $name, 'bytes' => $bytes];
        ($this->before)(++$this->count);
    }

    public function read(string $path): ?string
    {
        $this->step("read {$path}");

        return $this->inner->read($path);
    }

    public function write(string $path, string $bytes): void
    {
        $this->step("write {$path}", strlen($bytes));
        $this->inner->write($path, $bytes);
    }

    public function replace(string $from, string $to): void
    {
        $this->step("replace {$to}");
        $this->inner->replace($from, $to);
    }

    public function delete(string $path): void
    {
        $this->step("delete {$path}");
        $this->inner->delete($path);
    }

    public function link(string $target, string $link): void
    {
        $this->step("link {$link}");
        $this->inner->link($target, $link);
    }

    public function readLink(string $link): ?string
    {
        $this->step("readLink {$link}");

        return $this->inner->readLink($link);
    }

    public function names(string $dir): array
    {
        $this->step("names {$dir}");

        return $this->inner->names($dir);
    }

    public function removeEmptyDir(string $dir): void
    {
        $this->step("removeEmptyDir {$dir}");
        $this->inner->removeEmptyDir($dir);
    }
}
