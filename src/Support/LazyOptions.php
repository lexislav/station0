<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * Options of a `select` a function supplies (Registrar::pageFields(),
 * `'options' => fn (): array => …`). The function runs when somebody needs the
 * list, at most once per request, also when it fails: then the failure is
 * reported and the list is null (= unknown, not empty).
 */
final class LazyOptions
{
    private bool $loaded = false;
    private ?array $options = null;

    /**
     * @param string $id what the options belong to; stands for them where a schema is serialized
     * @param \Closure(): array<int|string, mixed> $source
     * @param ?\Closure(string $error): void $onError
     */
    public function __construct(
        public readonly string $id,
        private readonly \Closure $source,
        private readonly ?\Closure $onError = null,
    ) {}

    /** The options as `options:` would write them; null = the function failed. */
    public function get(): ?array
    {
        if ($this->loaded) {
            return $this->options;
        }
        $this->loaded = true;
        try {
            $options = ($this->source)();
            if (!is_array($options)) {
                throw new \UnexpectedValueException('an array expected, got ' . get_debug_type($options));
            }
            $this->options = $options;
        } catch (\Throwable $e) {
            if ($this->onError !== null) {
                ($this->onError)($e->getMessage());
            }
        }
        return $this->options;
    }

    /** A closure can't be serialized; code that hashes a schema needs only to tell fields apart. */
    public function __serialize(): array
    {
        return ['id' => $this->id];
    }

    public function __unserialize(array $data): void
    {
        throw new \LogicException('Options supplied by a function cannot be restored.');
    }
}
