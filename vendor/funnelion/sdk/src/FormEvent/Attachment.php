<?php

declare(strict_types=1);

namespace Funnelion\FormEvent;

/**
 * A file the visitor uploaded with the form.
 *
 * Funnelion keeps the file and offers it for download on the lead event.
 * One submission can carry several: build one Attachment per file, also
 * when one field took several files.
 *
 * $contents null sends only the description (name, type, size): the lead
 * event then records that a file was there without holding it. fromPath()
 * does that for a file over $maxBytes, and Request does it for files past
 * the per-submission budget, so a large upload never makes the request
 * too big for Funnelion to accept.
 */
final class Attachment
{
    /** Largest single file Funnelion keeps. */
    public const MAX_FILE_BYTES = 10 * 1024 * 1024;

    public function __construct(
        public readonly string $filename,
        public readonly ?string $contents = null,
        public readonly ?string $field = null,
        public readonly ?string $contentType = null,
        public readonly ?int $size = null,
    ) {
        if (trim($filename) === '') {
            throw new \InvalidArgumentException('filename must not be empty.');
        }
    }

    /**
     * Read a file from disk. Over $maxBytes, or unreadable, it becomes a
     * description only.
     */
    public static function fromPath(
        string $path,
        ?string $field = null,
        ?string $filename = null,
        ?string $contentType = null,
        int $maxBytes = self::MAX_FILE_BYTES,
    ): self {
        $name = $filename ?? basename($path);
        $size = is_file($path) ? filesize($path) : false;
        $size = $size === false ? null : $size;

        $contents = null;
        if ($size !== null && $size <= $maxBytes && is_readable($path)) {
            $read = file_get_contents($path);
            $contents = $read === false ? null : $read;
        }

        if ($contentType === null && function_exists('mime_content_type') && is_file($path)) {
            $detected = @mime_content_type($path);
            $contentType = is_string($detected) && $detected !== '' ? $detected : null;
        }

        return new self($name, $contents, $field, $contentType, $size);
    }

    /** A copy without the file body: only the description is sent. */
    public function described(): self
    {
        return new self($this->filename, null, $this->field, $this->contentType, $this->size());
    }

    public function size(): ?int
    {
        return $this->contents !== null ? strlen($this->contents) : $this->size;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $out = ['filename' => $this->filename];
        if ($this->field !== null && $this->field !== '') {
            $out['field'] = $this->field;
        }
        if ($this->contentType !== null && $this->contentType !== '') {
            $out['content_type'] = $this->contentType;
        }
        if ($this->size() !== null) {
            $out['size'] = $this->size();
        }
        if ($this->contents !== null) {
            $out['content_base64'] = base64_encode($this->contents);
        }

        return $out;
    }
}
