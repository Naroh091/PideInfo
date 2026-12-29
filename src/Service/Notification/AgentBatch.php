<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\UserNotification;

/**
 * Read-side fusion of an `agent_document_downloaded` notice with the
 * `document_imported` notices the analyzer emits afterwards for the same files
 * (AgentWebhookProcessor emits one notice per batch, then ProcessDocument*Handler
 * one per document). One logical batch; both legs stay in the group detail.
 */
final class AgentBatch
{
    /** @var list<UserNotification> */
    private array $imports = [];

    /** @param list<string> $filenames */
    public function __construct(
        private readonly UserNotification $download,
        private readonly array $filenames,
    ) {
    }

    public function addImport(UserNotification $import): void
    {
        $this->imports[] = $import;
    }

    public function getDownload(): UserNotification
    {
        return $this->download;
    }

    /** @return list<string> */
    public function getFilenames(): array
    {
        return $this->filenames;
    }

    /** @return list<UserNotification> */
    public function getImports(): array
    {
        return $this->imports;
    }

    public function getDocumentCount(): int
    {
        return \count($this->filenames);
    }

    /** Files whose analysis already produced a document_imported notice. */
    public function getAnalyzedCount(): int
    {
        return \count($this->imports);
    }
}
