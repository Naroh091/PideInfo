<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\AccessRequest;
use App\Entity\AccessRequestComplaint;
use App\Entity\StatusHistory;
use App\Repository\AccessRequestRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Uid\Uuid;

/**
 * One-off repair for expedientes whose complaint was upheld BEFORE an upheld
 * complaint moved the request to "Pendiente de recepción": the position kept
 * the `finished` written by the original denial, so they still show as
 * "Finalizada" although the information was never received.
 *
 * A `finished` position is only legitimate after an upheld complaint when the
 * user closed the expediente LATER (a status → finished row after the
 * complaint → complaint_granted row in StatusHistory). Everything else is
 * moved to `granted`.
 *
 * Dry-run by default. `--apply` writes the position + a StatusHistory row
 * tagged `[backfill]` — WITHOUT user notifications (it is a data repair, not
 * news for the user). `--request=<uuid>` scopes it to one expediente.
 */
#[AsCommand(
    name: 'app:complaints:fix-upheld-position',
    description: 'Pasa a "Pendiente de recepción" las solicitudes con reclamación estimada que quedaron en "Finalizada" sin haber recibido la información',
)]
final class FixUpheldComplaintPositionCommand extends Command
{
    public function __construct(
        private readonly AccessRequestRepository $accessRequests,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Escribe los cambios (por defecto: dry-run)');
        $this->addOption('request', null, InputOption::VALUE_REQUIRED, 'UUID de una única solicitud');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $apply = (bool) $input->getOption('apply');

        $qb = $this->accessRequests->createQueryBuilder('ar')
            ->join('ar.complaint', 'c')
            ->andWhere('c.status = :upheld')
            ->andWhere('ar.status = :finished')
            ->setParameter('upheld', AccessRequestComplaint::STATUS_GRANTED)
            ->setParameter('finished', AccessRequest::STATUS_FINISHED);

        $requestId = $input->getOption('request');
        if ($requestId !== null) {
            if (!Uuid::isValid((string) $requestId)) {
                $io->error('UUID no válido.');
                return Command::INVALID;
            }
            $qb->andWhere('ar.id = :id')->setParameter('id', Uuid::fromString((string) $requestId), 'uuid');
        }

        $rows = [];
        foreach ($qb->getQuery()->toIterable() as $request) {
            /** @var AccessRequest $request */
            if (!self::needsRepair($request->getStatusHistory())) {
                continue;
            }

            $rows[] = [(string) $request->getId(), $request->getExternalId() ?? '—', $request->getTitle()];

            if ($apply) {
                $request->setStatus(AccessRequest::STATUS_GRANTED);
                $history = new StatusHistory();
                $history->setAccessRequest($request);
                $history->setStatusType(StatusHistory::TYPE_STATUS);
                $history->setFromStatus(AccessRequest::STATUS_FINISHED);
                $history->setToStatus(AccessRequest::STATUS_GRANTED);
                $history->setNotes('[backfill] Reclamación estimada: pendiente de recibir la información (la posición "Finalizada" era anterior a la estimación).');
                $this->em->persist($history);
            }
        }

        if ($apply) {
            $this->em->flush();
        }

        $io->table(['Solicitud', 'Expediente', 'Título'], $rows);
        $io->success(sprintf('%d solicitud(es) %s.', count($rows), $apply ? 'corregidas' : 'a corregir (dry-run; usa --apply)'));

        return Command::SUCCESS;
    }

    /**
     * True when no status → finished row is later than the latest
     * complaint → complaint_granted row (i.e. the `finished` predates the
     * upholding). Without any upholding row the history is inconclusive and
     * the expediente is left alone.
     *
     * @param iterable<StatusHistory> $history
     */
    public static function needsRepair(iterable $history): bool
    {
        $upheldAt = null;
        $finishedAt = null;
        foreach ($history as $row) {
            if ($row->getStatusType() === StatusHistory::TYPE_COMPLAINT
                && $row->getToStatus() === AccessRequestComplaint::STATUS_GRANTED
                && $row->getFromStatus() !== AccessRequestComplaint::STATUS_GRANTED
            ) {
                $upheldAt = max($upheldAt ?? $row->getCreatedAt(), $row->getCreatedAt());
            }
            if ($row->getStatusType() === StatusHistory::TYPE_STATUS
                && in_array($row->getToStatus(), [AccessRequest::STATUS_FINISHED, AccessRequest::STATUS_GRANTED_COMPLETED], true)
            ) {
                $finishedAt = max($finishedAt ?? $row->getCreatedAt(), $row->getCreatedAt());
            }
        }

        if ($upheldAt === null) {
            return false;
        }

        return $finishedAt === null || $finishedAt <= $upheldAt;
    }
}
