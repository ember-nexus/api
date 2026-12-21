<?php

declare(strict_types=1);

// Stub of the `EmberNexus\Workers` PHP extension (lib/Workers/extension), for static analysis only. It is referenced by
// PHPStan (scanFiles) and Psalm (stubs) and is not loaded at runtime.

namespace EmberNexus\Workers;

/**
 * Replaces the workers with the ones of the JSON request, `{"version": int, "internalTypes": [string], "workers":
 * [...]}`. Answers `{"version": int}` or `{"error": string}`.
 */
function workersLoad(string $request): string
{
}

/**
 * Decides which workers get a job for an event, `{"version": int, "event": string, "elementType": string, "mode":
 * string, "parameters": {...}, "timeoutMs": int, "probeOnly": bool}`. Answers `{"needsReload": bool, "version": int,
 * "hasCandidates": bool, "matches": [{"workerId": string, "candidates": [string]}], "errors": {...}}` or
 * `{"error": string}`.
 */
function workersMatch(string $request): string
{
}

/**
 * Picks the priority queue with smooth weighted round robin, `{"worker": string, "order": [string], "weights": {...},
 * "nonEmpty": [string]}`. Answers `{"priority": string}`.
 */
function workersPickPriority(string $request): string
{
}

/**
 * The version of the loaded workers, -1 if none were loaded.
 */
function workersVersion(): int
{
}
