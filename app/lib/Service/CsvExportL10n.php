<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCP\IL10N;

/**
 * GitHub #48: column headers and status values of the course CSV exports (certificate report,
 * at-risk list, class summary) in the language of the person who exports them. They used to be
 * fixed German or English, and the at-risk reasons were German sentences.
 *
 * Keys follow the German-source convention. No key contains a percent sign: Nextcloud runs every
 * translation through vsprintf, where a bare "%" throws. Percent units are appended outside t().
 */
class CsvExportL10n {
    /** Lets Excel read the file as UTF-8 (names and Cyrillic or Arabic headers). */
    public const BOM = "\xEF\xBB\xBF";
    public const CONTENT_TYPE = 'text/csv; charset=utf-8';

    private ?IL10N $l;

    public function __construct(?IL10N $l = null) {
        $this->l = $l;
    }

    /** @param list<string> $params */
    private function t(string $text, array $params = []): string {
        if ($this->l !== null) {
            return $this->l->t($text, $params);
        }
        return $params === [] ? $text : vsprintf($text, $params);
    }

    /** @return list<string> */
    public function certReportHeader(): array {
        return [
            // The person's name: the generic 'Name' is a thing's name (ru "Название").
            $this->t('Name (Person)'),
            $this->t('Bestanden am'),
            $this->t('Ergebnis') . ' (%)',
            $this->t('Gültig bis'),
            $this->t('Verifizierungs-ID'),
            $this->t('Status'),
        ];
    }

    public function certStatus(bool $expired): string {
        return $expired ? $this->t('Abgelaufen (Zertifikatsstatus)') : $this->t('Gültig (Zertifikatsstatus)');
    }

    /** @return list<string> */
    public function coverageHeader(): array {
        return [
            $this->t('Name (Person)'),
            $this->t('Status'),
            $this->t('Letztes Zertifikat'),
            $this->t('Gültig bis'),
            $this->t('Pflicht-Pools nach heutiger Regel bestanden'),
            $this->t('Pflicht-Pools gesamt'),
            $this->t('Pflichtinhalte bestätigt'),
            $this->t('Pflichtinhalte gesamt'),
            $this->t('Kontostatus'),
        ];
    }

    /** The column "Account status" of the course exports: filled for a disabled account only. */
    public function accountStatus(bool $disabled): string {
        return $disabled ? $this->t('Konto deaktiviert') : '';
    }

    /** One coverage status code (CertificateReportService::COVERAGE_STATUSES) as a label. */
    public function coverageStatus(string $status): string {
        return match ($status) {
            'current' => $this->t('Aktuell (Abdeckungsstatus)'),
            'renewal_open' => $this->t('Erneuerung offen (Abdeckungsstatus)'),
            'expired' => $this->t('Abgelaufen, in Kulanzzeit (Abdeckungsstatus)'),
            'overdue' => $this->t('Überfällig (Abdeckungsstatus)'),
            'never_passed' => $this->t('Nie bestanden (Abdeckungsstatus)'),
            default => $status,
        };
    }

    /** @return list<string> */
    public function atRiskHeader(): array {
        return [
            // The person's name: the generic 'Name' is a thing's name (ru "Название").
            $this->t('Name (Person)'),
            $this->t('Risikostufe'),
            $this->t('Kritische Karten'),
            $this->t('Risikogründe'),
            $this->t('Trefferquote') . ' (%)',
            $this->t('Zuletzt aktiv'),
        ];
    }

    public function riskLevel(string $level): string {
        return match ($level) {
            'high' => $this->t('Hohes Risiko'),
            'medium' => $this->t('Mittleres Risiko'),
            default => $level,
        };
    }

    /**
     * The reasons of one at-risk entry from its codes, as the participants tab shows them. An
     * entry without codes (older service) keeps its stored sentences.
     *
     * @param array<string, mixed> $student
     */
    public function riskReasons(array $student): string {
        $codes = $student['risk_reason_codes'] ?? null;
        if (!is_array($codes)) {
            return implode('; ', array_map('strval', (array)($student['risk_reasons'] ?? [])));
        }
        $labels = [];
        foreach ($codes as $entry) {
            $code = (string)($entry['code'] ?? '');
            $n = (string)(int)($entry['n'] ?? 0);
            $labels[] = match ($code) {
                'inactive_days' => str_replace('{n}', $n, $this->t('Inaktiv seit {n} Tagen')),
                'never_active' => $this->t('Noch nie aktiv gewesen'),
                'low_accuracy' => $this->t('Trefferquote: %s', [$n . ' %']),
                'critical_cards' => str_replace('{n}', $n, $this->t('Kritische Karten: {n}')),
                'box_one_share' => $this->t('Karten in Box 1: %s', [$n . ' %']),
                'streak_lost' => str_replace('{n}', $n, $this->t('Streak verloren (war {n})')),
                'few_sessions' => str_replace('{n}', $n, $this->t('Sessions in 14 Tagen: {n}')),
                // GitHub #68: the reasons of a course without Leitner.
                'not_passed' => $this->t('Noch nicht bestanden'),
                'deadline_overdue' => $this->t('Frist überschritten'),
                'deadline_days' => str_replace('{n}', $n, $this->t('Tage bis Fristende: {n}')),
                'certificate_expired' => $this->t('Zertifikat abgelaufen'),
                'renewal_open' => $this->t('Erneuerung offen'),
                default => $code,
            };
        }
        return implode('; ', $labels);
    }

    /**
     * The report of a notice (NoticeReportCsv): one line per person and document. The readable
     * times are followed by the same times as Unix seconds, for sorting and re-import.
     *
     * @return list<string>
     */
    public function noticeHeader(): array {
        $unix = ' (Unix)';
        return [
            // The person's name: the generic 'Name' is a thing's name (ru "Название").
            $this->t('Name (Person)'),
            $this->t('Zugewiesen über'),
            $this->t('Zugewiesen seit'),
            $this->t('Ausgeschieden am'),
            $this->t('Grund des Ausscheidens'),
            $this->t('Dokument'),
            $this->t('Aktuelle Version'),
            $this->t('SHA256 (gekürzt)'),
            $this->t('Fällig am'),
            $this->t('Status'),
            $this->t('Bestätigt am'),
            $this->t('Bestätigte Version'),
            $this->t('Tage verspätet'),
            $this->t('Letzte Erinnerung'),
            $this->t('Zugewiesen seit') . $unix,
            $this->t('Ausgeschieden am') . $unix,
            $this->t('Fällig am') . $unix,
            $this->t('Bestätigt am') . $unix,
            $this->t('Letzte Erinnerung') . $unix,
            // last, so the columns before keep their place for whoever reads the file by position
            $this->t('Kontostatus'),
        ];
    }

    /** One state of a person for a document (NoticeStatus); null = the notice is still a draft. */
    public function noticeStatus(?string $status): string {
        return match ($status) {
            'on_time' => $this->t('Rechtzeitig bestätigt'),
            'late' => $this->t('Verspätet bestätigt'),
            'open' => $this->t('Offen'),
            'overdue' => $this->t('Überfällig'),
            'left' => $this->t('Ausgeschieden'),
            'disabled' => $this->t('Konto deaktiviert'),
            null => $this->t('Noch nicht veröffentlicht'),
            default => $status,
        };
    }

    /** Why a person left a notice (NoticeAssignmentService::LEFT_*); empty for someone assigned now. */
    public function noticeLeftReason(?string $reason): string {
        return match ($reason) {
            null, '' => '',
            'removed' => $this->t('entfernt'),
            'group_left' => $this->t('hat die Gruppe verlassen'),
            'group_unlinked' => $this->t('Gruppe nicht mehr zugewiesen'),
            'group_deleted' => $this->t('Gruppe gelöscht'),
            'instructor' => $this->t('jetzt Lehrkraft des Aushangs'),
            default => $reason,
        };
    }

    /**
     * How a person is assigned now: directly, through linked groups (their names), or both.
     *
     * @param list<string> $groupNames
     */
    public function noticeVia(bool $direct, array $groupNames): string {
        if ($groupNames === []) {
            return $direct ? $this->t('direkt zugewiesen') : '';
        }
        $groups = implode(', ', $groupNames);
        return $direct
            ? str_replace('{groups}', $groups, $this->t('direkt und über Gruppe {groups}'))
            : str_replace('{groups}', $groups, $this->t('über Gruppe {groups}'));
    }

    /** @return list<string> */
    public function classSummaryHeader(): array {
        return [
            $this->t('Benutzer-ID'),
            $this->t('XP'),
            $this->t('Level'),
            $this->t('Trefferquote') . ' (%)',
            $this->t('Beherrschung') . ' (%)',
            $this->t('Sessions'),
            $this->t('Streak'),
            $this->t('Abzeichen'),
            $this->t('Gewonnene Duelle'),
            $this->t('Schwarm-Beiträge'),
            $this->t('Kontostatus'),
        ];
    }
}
