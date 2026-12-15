<?php
declare(strict_types=1);

namespace OCA\Learning\Command;

use OCA\Learning\Service\Notice\NoticeException;
use OCA\Learning\Service\Notice\NoticeVerifier;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * OCC command: is the record of one notice consistent with the audit chain and the stored files?
 *
 * Usage:
 *   php occ learning:notices:verify <courseId>          # human-readable
 *   php occ learning:notices:verify <courseId> --json   # machine-readable
 *
 * Every assignment period and every confirmation has its chain event, every round's due date
 * follows from its own snapshot, and every version's sha256 matches its evidence copy (or, for
 * the latest version without one, the file). The rules are in NoticeVerifier.
 *
 * Exit 0 when everything holds (warnings allowed), 1 on any mismatch, 2 (INVALID) for a course
 * id that is no notice. The chain's own integrity is checked by learning:audit:verify.
 */
class NoticeVerifyCommand extends Command {
    public function __construct(
        private NoticeVerifier $verifier,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this
            ->setName('learning:notices:verify')
            ->setDescription('Check a notice against the audit chain and its evidence copies: periods, confirmations, due dates, sha256 of every version')
            ->addArgument('courseId', InputArgument::REQUIRED, 'Course id of the notice')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output the result as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $raw = $input->getArgument('courseId');
        if (!is_string($raw) || !ctype_digit($raw) || (int)$raw <= 0) {
            $output->writeln('<error>courseId must be a positive integer</error>');
            return Command::INVALID;
        }
        $courseId = (int)$raw;
        try {
            $result = $this->verifier->verify($courseId);
        } catch (NoticeException $e) {
            $output->writeln(sprintf(
                '<error>Course %d %s</error>',
                $courseId,
                $e->errorCode() === 'not_a_notice' ? 'is no notice' : 'does not exist',
            ));
            return Command::INVALID;
        }
        $ok = $result['failures'] === [];

        if ((bool)$input->getOption('json')) {
            $output->writeln((string)json_encode([
                'ok' => $ok,
                'course_id' => $courseId,
                'counts' => $result['counts'],
                'failures' => $result['failures'],
                'warnings' => $result['warnings'],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return $ok ? Command::SUCCESS : Command::FAILURE;
        }

        foreach ($result['warnings'] as $warning) {
            $output->writeln('<comment>⚠ ' . $warning . '</comment>');
        }
        $counts = $result['counts'];
        $summary = sprintf(
            '%d assignment periods, %d rounds, %d confirmations, %d versions, %d chain events',
            $counts['periods'], $counts['rounds'], $counts['confirmations'], $counts['versions'], $counts['events'],
        );
        if ($ok) {
            $output->writeln('<info>✓ Notice ' . $courseId . ' is consistent (' . $summary . ')</info>');
            $output->writeln('The chain itself (hashes, signatures): occ learning:audit:verify');
            return Command::SUCCESS;
        }
        foreach ($result['failures'] as $failure) {
            $output->writeln('<error>✗ ' . $failure . '</error>');
        }
        $output->writeln(sprintf('Notice %d: %d mismatch(es) (%s)', $courseId, count($result['failures']), $summary));
        return Command::FAILURE;
    }
}
