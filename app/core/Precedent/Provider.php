<?php
namespace App\Core\Precedent;

// A precedent bank in someone else's cloud drive. Read-only. Every id here belongs to the provider, never to this app.
interface Provider {
    public function configured(): bool;

    // Turns a pasted folder link into the root: ['id', 'name', 'drive_id', 'path'].
    public function resolveRoot(string $link): array;

    // Children of a folder: [['id', 'name', 'folder' => bool, 'viewable' => bool, 'size' => ?int]]
    public function children(array $root, string $folderId): array;

    // One item: ['id', 'name', 'folder' => bool, 'viewable' => bool]
    public function item(array $root, string $id): array;

    // True when $id is the root or inside it.
    public function isUnder(array $root, string $id): bool;

    // The file as PDF bytes. Throws UserMessageException when it cannot be previewed.
    public function pdf(array $root, string $id): string;
}
