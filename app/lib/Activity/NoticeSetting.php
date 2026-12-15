<?php
declare(strict_types=1);

namespace OCA\Learning\Activity;

/**
 * Notices to read and confirm: someone got a notice, a document of it has a new version, or a
 * reminder before the due date. Email on by default: confirming by a date is the whole point.
 */
class NoticeSetting extends LearningActivitySetting {
    public const ID = 'learning_notice';

    public function getIdentifier(): string {
        return self::ID;
    }

    public function getName(): string {
        return $this->l10n->t('Aushänge zum Lesen und Bestätigen');
    }

    public function getPriority(): int {
        return 57;
    }

    public function isDefaultEnabledMail(): bool {
        return true;
    }
}
