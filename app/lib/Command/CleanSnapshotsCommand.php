<?php
declare(strict_types=1);

namespace OCA\Learning\Command;

use OCA\Learning\Service\CourseSnapshotEraser;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * OCC command for course summaries and course archives that still name accounts deleted before the
 * deletion of an account removed them itself (UserDeletedListener).
 *
 * Usage:
 *   php occ learning:snapshots:clean           # list the accounts, change nothing
 *   php occ learning:snapshots:clean --apply   # remove them
 *
 * Not an automatic repair step: an account of a directory (LDAP) that does not answer looks like a
 * deleted one, so an administrator reads the list first.
 */
class CleanSnapshotsCommand extends Command {
    public function __construct(
        private readonly CourseSnapshotEraser $eraser,
        private readonly IUserManager $userManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this
            ->setName('learning:snapshots:clean')
            ->setDescription('Remove deleted accounts from course summaries and course archives (only lists them without --apply)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Remove the listed accounts');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $gone = array_values(array_filter(
            $this->eraser->namedUserIds(),
            fn (string $uid): bool => !$this->userManager->userExists($uid)
        ));
        if ($gone === []) {
            $output->writeln('<info>No deleted accounts in the course snapshots</info>');
            return Command::SUCCESS;
        }
        $apply = (bool)$input->getOption('apply');
        foreach ($gone as $uid) {
            if ($apply) {
                $this->eraser->eraseUser($uid);
            }
            $output->writeln($uid);
        }
        $output->writeln($apply
            ? '<info>' . count($gone) . ' account(s) removed from the course snapshots</info>'
            : '<comment>' . count($gone) . ' account(s) not found. Check the list (an LDAP directory that does not answer looks the same), then run again with --apply</comment>');
        return Command::SUCCESS;
    }
}
