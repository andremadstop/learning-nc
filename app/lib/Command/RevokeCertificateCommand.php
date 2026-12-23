<?php
declare(strict_types=1);

namespace OCA\Learning\Command;

use OCA\Learning\Db\CertificateMapper;
use OCA\Learning\Service\CertificateRevocationService;
use OCA\Learning\Service\CourseArchiveService;
use OCP\AppFramework\Db\DoesNotExistException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * OCC command to withdraw one certificate by the id printed on it.
 *
 * Usage: php occ learning:cert:revoke <certificate-id>
 *
 * The course's instructors can withdraw a certificate only while the course exists. For a course
 * that was deleted before courses with valid certificates were protected from it, this is the only
 * way. Written to the audit chain like any other withdrawal, with 'occ' as the actor.
 */
class RevokeCertificateCommand extends Command {
    public function __construct(
        private readonly CertificateMapper $certificateMapper,
        private readonly CertificateRevocationService $revocations,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this
            ->setName('learning:cert:revoke')
            ->setDescription('Withdraw a certificate by its certificate ID, also when its course was deleted')
            ->addArgument('certificateId', InputArgument::REQUIRED, 'The certificate ID printed on the certificate (UUID)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $id = $input->getArgument('certificateId');
        $id = is_string($id) ? strtolower(trim($id)) : '';
        try {
            $certificate = $this->certificateMapper->findByVerificationId($id);
        } catch (DoesNotExistException $e) {
            $output->writeln('<error>No certificate with this ID</error>');
            return Command::FAILURE;
        }
        try {
            $first = $this->revocations->revoke($certificate, CourseArchiveService::SYSTEM_ACTOR);
        } catch (\Throwable $e) {
            $output->writeln('<error>Nothing was changed: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        $output->writeln($first
            ? '<info>Certificate ' . $id . ' withdrawn</info>'
            : '<comment>Certificate ' . $id . ' was already withdrawn</comment>');
        return Command::SUCCESS;
    }
}
