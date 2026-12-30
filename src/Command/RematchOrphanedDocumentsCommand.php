<?php

namespace App\Command;

use App\Entity\Document;
use App\Repository\DocumentRepository;
use App\Repository\UserRepository;
use App\Service\Document\AccessRequestMatcher;
use App\Service\Document\Matching\MatchDecision;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Re-runs the document match hierarchy (AccessRequestMatcher::decide, the
 * same code as the upload handlers) over orphaned documents, using the
 * analysis already stored in aiMetadata — no new AI call.
 *
 * DRY-RUN BY DEFAULT: prints the level reached per document
 * (reference / agentic / semantic / suggested / ambiguous / none). Only
 * --apply writes:
 *  - reference/agentic/semantic → link (MATCH_REFERENCE / MATCH_SEMANTIC) and
 *    feed back a missing complaint reference (never overwrites);
 *  - suggested → provisional link (MATCH_KEYWORDS) so the verification modal
 *    asks the user;
 *  - ambiguous/none → stays orphan; the candidates are stored for the modal.
 * Document effects (status, deadlines) are NOT applied, as before.
 */
#[AsCommand(
    name: 'app:rematch-orphaned-documents',
    description: 'Try to match orphaned documents (without access request) to existing requests (dry-run unless --apply)',
)]
class RematchOrphanedDocumentsCommand extends Command
{
    public function __construct(
        private readonly DocumentRepository $documentRepository,
        private readonly UserRepository $userRepository,
        private readonly AccessRequestMatcher $matcher,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Write the links (default: dry-run, nothing is changed)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Kept for compatibility: dry-run is now the default')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Maximum number of documents to process', 100)
            ->addOption('user', 'u', InputOption::VALUE_REQUIRED, 'Only orphaned documents uploaded by this user (email)')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $apply = (bool) $input->getOption('apply') && !$input->getOption('dry-run');
        $limit = (int) $input->getOption('limit');

        $io->title('Rematching Orphaned Documents');
        if (!$apply) {
            $io->note('Dry-run (default): no changes will be made. Use --apply to write.');
        }

        $email = $input->getOption('user');
        if ($email !== null) {
            $user = $this->userRepository->findOneBy(['email' => $email]);
            if ($user === null) {
                $io->error(sprintf('User %s not found.', $email));

                return Command::FAILURE;
            }
            $orphanedDocuments = $this->documentRepository->findOrphanedByUser($user, $limit);
        } else {
            $orphanedDocuments = $this->documentRepository->findOrphanedDocuments($limit);
        }
        if (empty($orphanedDocuments)) {
            $io->success('No orphaned documents found.');

            return Command::SUCCESS;
        }

        $rows = [];
        $counts = array_fill_keys([
            MatchDecision::LEVEL_REFERENCE, MatchDecision::LEVEL_AGENTIC, MatchDecision::LEVEL_SEMANTIC,
            MatchDecision::LEVEL_SUGGESTED, MatchDecision::LEVEL_AMBIGUOUS, MatchDecision::LEVEL_NONE,
        ], 0);

        foreach ($orphanedDocuments as $document) {
            $analysis = $document->getAiMetadata() ?? [];
            $analysis['documentType'] = $document->getType();

            $decision = $this->matcher->decide($document->getUploadedBy(), $document, $analysis);
            $counts[$decision->level]++;

            $rows[] = [
                mb_strimwidth($document->getOriginalFilename(), 0, 45, '…'),
                $decision->level,
                $decision->score !== null ? sprintf('%.2f', $decision->score) : '—',
                $decision->request ? mb_strimwidth($decision->request->getTitle(), 0, 40, '…') : sprintf('%d candidatos', \count($decision->candidates)),
                mb_strimwidth(implode(' · ', $decision->reasons), 0, 80, '…'),
            ];

            if ($apply) {
                $this->apply($document, $decision, $analysis);
            }
        }

        $io->table(['Documento', 'Nivel', 'Score', 'Solicitud', 'Motivo'], $rows);
        $io->table(['Nivel', 'Documentos'], array_map(null, array_keys($counts), array_values($counts)));

        if ($apply) {
            $this->entityManager->flush();
            $io->success('Applied.');
        } else {
            $io->warning('Dry-run: run with --apply to write these links.');
        }

        return Command::SUCCESS;
    }

    /** @param array<string, mixed> $analysis */
    private function apply(Document $document, MatchDecision $decision, array $analysis): void
    {
        $metadata = $document->getAiMetadata() ?? [];
        $metadata['matching'] = $decision->toAudit() + ['source' => 'app:rematch-orphaned-documents'];

        if ($decision->links()) {
            $document->setAccessRequest($decision->request);
            $document->setMatchMethod($decision->matchMethod());
            if ($decision->isCertain()) {
                $recorded = $this->matcher->recordComplaintReference($decision->request, $analysis, $document);
                if ($recorded !== null) {
                    $metadata['matching']['complaintReference'] = $recorded;
                }
            }
        }

        $document->setAiMetadata($metadata);
    }
}
