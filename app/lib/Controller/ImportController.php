<?php
declare(strict_types=1);
namespace OCA\Learning\Controller;

use OCA\Learning\Db\Question;
use OCA\Learning\Db\QuestionMapper;
use OCA\Learning\Db\Answer;
use OCA\Learning\Db\AnswerMapper;
use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Db\PoolShareMapper;
use OCA\Learning\Service\PoolBulkImportService;
use OCA\Learning\Service\PoolJsonFormat;
use OCA\Learning\Service\QuestionService;
use OCA\Learning\Service\RichFeedbackFormat;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;

#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
class ImportController extends Controller {
    /** Questions per import (CSV records after the header, JSON items). */
    private const MAX_ITEMS = 500;
    /** Records readCsv() reads at most per delimiter: a header plus MAX_ITEMS, plus one to see "too many". */
    private const CSV_MAX_RECORDS = self::MAX_ITEMS + 2;
    /** Answers a question keeps; more are cut off (JSON) or refused (CSV). */
    private const MAX_ANSWERS = 8;
    /** Answers a JSON item may list at all before it is refused instead of cut to MAX_ANSWERS. */
    private const MAX_RAW_ANSWERS = 50;
    private const MAX_ANSWER_LENGTH = 2000;

    private QuestionMapper $questionMapper;
    private AnswerMapper $answerMapper;
    private PoolMapper $poolMapper;
    private PoolShareMapper $shareMapper;
    private IConfig $config;
    private IDBConnection $db;
    private ?string $userId;
    private IL10N $l10n;
    private PoolBulkImportService $poolImport;

    public function __construct(
        string $appName,
        IRequest $request,
        QuestionMapper $questionMapper,
        AnswerMapper $answerMapper,
        PoolMapper $poolMapper,
        PoolShareMapper $shareMapper,
        IConfig $config,
        IDBConnection $db,
        ?string $userId,
        IL10N $l10n,
        PoolBulkImportService $poolImport
    ) {
        parent::__construct($appName, $request);
        $this->questionMapper = $questionMapper;
        $this->answerMapper = $answerMapper;
        $this->poolMapper = $poolMapper;
        $this->shareMapper = $shareMapper;
        $this->config = $config;
        $this->db = $db;
        $this->userId = $userId;
        $this->l10n = $l10n;
        // Translations of question and answers: checked and stored by the same code as in
        // occ learning:import-pool-json / Import pools (5.18.0).
        $this->poolImport = $poolImport;
    }

    private function getMaxImportBytes(): int {
        $maxMb = (int)$this->config->getAppValue('learning', 'max_import_size_mb', '2');
        $maxMb = max(1, min(10, $maxMb));
        return $maxMb * 1024 * 1024;
    }

    private function canEditPool(int $poolId): bool {
        try {
            $this->poolMapper->find($poolId, $this->userId);
            return true;
        } catch (DoesNotExistException $e) {
            $share = $this->shareMapper->findByPoolAndUser($poolId, $this->userId);
            return $share !== null && $share->getPermission() === 'edit';
        }
    }

    /**
     * Strip UTF-8 BOM and normalize encoding.
     */
    private function normalizeText(string $text): string {
        // Strip UTF-8 BOM
        if (substr($text, 0, 3) === "\xEF\xBB\xBF") {
            $text = substr($text, 3);
        }
        // Try to fix Latin1/Windows-1252 → UTF-8
        if (!mb_check_encoding($text, 'UTF-8')) {
            $converted = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
            if ($converted !== false) {
                $text = $converted;
            }
        }
        return $text;
    }

    /**
     * Split CSV text into records of fields (RFC 4180): a field in double quotes may contain the
     * delimiter, line breaks and doubled quotes (""). Line breaks inside a field arrive as "\n".
     * Blank lines are skipped. There is no backslash escape (escape ''), so a field that ends in a
     * backslash ("C:\") stays intact.
     *
     * The importer used to split the text at every "\n" before parsing, which tore a quoted
     * multi-line question into several broken lines (GitHub #34).
     *
     * Reading stops after $limit records, so an oversized file is refused without first
     * holding every record of it in memory.
     *
     * @return list<list<string>>
     */
    private static function csvRecords(string $text, string $delimiter, int $limit = PHP_INT_MAX): array {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return [];
        }
        fwrite($stream, str_replace(["\r\n", "\r"], "\n", $text));
        rewind($stream);
        $records = [];
        while (count($records) < $limit && ($fields = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            if (count($fields) === 1 && trim((string)$fields[0]) === '') {
                continue; // blank line (fgetcsv returns [null]) or only spaces
            }
            $records[] = array_map(static fn ($f): string => (string)$f, $fields);
        }
        fclose($stream);
        return $records;
    }

    /** The record names the columns: it mentions question and answer, or Frage and Antwort. */
    private static function mentionsCsvColumns(array $fields): bool {
        $line = strtolower(implode(' ', $fields));
        return (str_contains($line, 'question') && str_contains($line, 'answer'))
            || (str_contains($line, 'frage') && str_contains($line, 'antwort'));
    }

    /**
     * The first field of an open-form record reads as a column name, not as a question: at most
     * four words (split at spaces and tabs) and no sentence mark (? . ! :). "Question text",
     * "Fragen", "question_text" are labels; "Explain question and answer." is a question.
     */
    private static function isCsvColumnLabel(string $text): bool {
        return strpbrk($text, '?.!:') === false && count(preg_split('/[ \t]+/', $text) ?: [$text]) <= 4;
    }

    /**
     * A first record that names the columns and does not itself import as a question. A question
     * that mentions "question" and "answer" (or "Frage" and "Antwort") has a correct-answer number
     * or is an open question, so it is read, not dropped (GitHub #65). Exception: every record in
     * the open-question form imports, so there the first field decides — a column name
     * (`question,model_answer,open`, `Question text,Model answer,open`, `Fragen,Antworten,open`)
     * keeps the record a header, as before #65.
     */
    private static function isCsvHeader(array $fields): bool {
        if (!self::mentionsCsvColumns($fields)) {
            return false;
        }
        $record = self::csvRecord($fields);
        return isset($record['error'])
            || ($record['type'] === 'open' && self::isCsvColumnLabel($record['text']));
    }

    /**
     * Names of a header column that holds the number of the correct answer, compared after
     * isCorrectColumn() lower-cases the name and turns runs of spaces, tabs, "_" and "-" into one
     * space. Whole names only: "Lösungsweg" or "Solution notes" is an explanation column.
     */
    private const CORRECT_COLUMN = '/^(?:correct(?: answer| number)?|right answer|richtig|richtige antwort|korrekt|korrekte antwort|solution|l(?:ö|oe)sung)$/u';

    /** The header field names the correct-answer column (CORRECT_COLUMN). */
    private static function isCorrectColumn(string $field): bool {
        $name = (string)preg_replace('/[ \t_-]+/', ' ', mb_strtolower(trim($field)));
        return preg_match(self::CORRECT_COLUMN, $name) === 1;
    }

    /**
     * Where a header puts the number of the correct answer (CORRECT_COLUMN: correct,
     * correct_answer, correct_number, richtig, korrekt, solution, Lösung, ...). Only the format's
     * own shape counts: question, at least two answer columns, then the correct column as the
     * last or second-last column (an explanation after it).
     *
     * @param list<string> $header
     * @return array{width: int, correct: int}|null
     */
    private static function csvColumns(array $header): ?array {
        foreach ($header as $i => $field) {
            if ($i >= 3 && self::isCorrectColumn($field)) {
                return $i < count($header) - 2 ? null : ['width' => count($header), 'correct' => $i];
            }
        }
        return null;
    }

    /**
     * One delimiter's reading: header, the header's columns, the data records, how many import, and
     * how many records are as wide as a header that names the correct column.
     *
     * @return array{header: list<string>|null, columns: array{width: int, correct: int}|null, records: list<list<string>>, importable: int, fitsHeader: int}
     */
    private static function csvReading(string $text, string $delimiter): array {
        $all = self::csvRecords($text, $delimiter, self::CSV_MAX_RECORDS);
        $header = isset($all[0]) && self::isCsvHeader($all[0]) ? $all[0] : null;
        $columns = $header === null ? null : self::csvColumns($header);
        $records = $header === null ? $all : array_slice($all, 1);
        $importable = 0;
        $fitsHeader = 0;
        foreach ($records as $record) {
            if ($columns !== null && count($record) === $columns['width']) {
                $fitsHeader++;
            }
            if (!isset(self::csvRecord($record, $columns)['error'])) {
                $importable++;
            }
        }
        return ['header' => $header, 'columns' => $columns, 'records' => $records, 'importable' => $importable, 'fitsHeader' => $fitsHeader];
    }

    /**
     * Read CSV with semicolon or comma. A header that names the correct column decides, when at
     * least as many records have its width as the other delimiter reads as questions: questions without a marked answer import under neither, and an explanation
     * "a; b; c; 1" must not become a question of its own. Otherwise whichever reads more records as
     * questions. Only when both
     * read the same number (also none) the old rule decides: the delimiter that splits the first
     * data record into more fields, a tie means comma. The first ';' no longer decides on its own:
     * an export writes "cd;ls;pwd" unquoted, and that file must stay a comma file (GitHub #65).
     * Each delimiter reads at most CSV_MAX_RECORDS records: more is refused anyway (importCsv()).
     *
     * @return array{header: list<string>|null, columns: array{width: int, correct: int}|null, records: list<list<string>>, importable: int, fitsHeader: int}
     */
    private static function readCsv(string $text): array {
        $comma = self::csvReading($text, ',');
        $semicolon = self::csvReading($text, ';');
        if ($semicolon['fitsHeader'] === 0 && $comma['fitsHeader'] > 0 && $comma['fitsHeader'] >= $semicolon['importable']) {
            return $comma;
        }
        if ($comma['fitsHeader'] === 0 && $semicolon['fitsHeader'] > 0 && $semicolon['fitsHeader'] >= $comma['importable']) {
            return $semicolon;
        }
        if ($comma['importable'] !== $semicolon['importable']) {
            return $comma['importable'] > $semicolon['importable'] ? $comma : $semicolon;
        }
        return count($semicolon['records'][0] ?? []) > count($comma['records'][0] ?? []) ? $semicolon : $comma;
    }

    /** A number from 1 to 8 that names one of $answerCount answers (is_numeric, then (int)). */
    private static function isCorrectNumber(string $value, int $answerCount): bool {
        return is_numeric($value) && (int)$value >= 1 && (int)$value <= 8 && (int)$value <= $answerCount;
    }

    /**
     * Answers (trimmed, empty ones dropped), correct index and explanation of a multiple-choice record.
     *
     *  1. With a header that names the correct column, and a record as wide as the header: the
     *     number in that column, when it is one (GitHub #65). An empty column means that no
     *     answer is marked: no other field is read as the solution.
     *  2. Otherwise the reading of every version before 5.18.0 (csvChoiceAsBefore()), when it
     *     imports: the last field as the number, so "Q,1,3,2,3" is answers 1,3,2 with number 3.
     *     When "answers, number, explanation" would import too (answers 1,3, number 2,
     *     explanation "3"), the record is ambiguous: it is read the old way and flagged, so the
     *     import warns.
     *  3. Otherwise "answers, number, explanation", when that reading imports: a numeric
     *     explanation is no longer read as the number of the correct answer when that reading
     *     cannot import (GitHub #65, eight answers and an explanation "2").
     *  4. Otherwise the old reading, so a record that imports neither way is refused as before.
     *
     * @param list<string> $fields
     * @param array{width: int, correct: int}|null $columns
     * @return array{answers: list<string>, correctIndex: int|null, explanation: string|null, ambiguous?: true}
     */
    private static function csvChoice(array $fields, ?array $columns): array {
        if ($columns !== null && count($fields) === $columns['width']) {
            $c = $columns['correct'];
            if (trim($fields[$c]) === '') {
                return ['answers' => self::cleanAnswers(array_slice($fields, 1, $c - 1)), 'correctIndex' => null, 'explanation' => null];
            }
            if (self::isCorrectNumber(trim($fields[$c]), $c - 1)) {
                return [
                    'answers' => self::cleanAnswers(array_slice($fields, 1, $c - 1)),
                    'correctIndex' => (int)trim($fields[$c]) - 1,
                    'explanation' => $c < count($fields) - 1 ? self::optionalCsvText($fields[count($fields) - 1]) : null,
                ];
            }
        }

        $asBefore = self::csvChoiceAsBefore($fields);
        $withExplanation = self::csvChoiceWithExplanation($fields);
        if (self::choiceImports($asBefore)) {
            // ambiguous only when the old reading took the last field as the number
            $lastIdx = count($fields) - 1;
            if ($lastIdx >= 2 && self::isCorrectNumber(trim($fields[$lastIdx]), $lastIdx - 1)
                && $withExplanation !== null && self::choiceImports($withExplanation)) {
                $asBefore['ambiguous'] = true;
            }
            return $asBefore;
        }
        if ($withExplanation !== null && self::choiceImports($withExplanation)) {
            return $withExplanation;
        }
        return $asBefore;
    }

    /** Answer texts trimmed, empty ones dropped. */
    private static function cleanAnswers(array $texts): array {
        return array_values(array_filter(array_map('trim', $texts), static fn (string $t): bool => $t !== ''));
    }

    /** An optional text field: trimmed, null when empty. */
    private static function optionalCsvText(string $value): ?string {
        $text = trim($value);
        return $text === '' ? null : $text;
    }

    /** The reading imports: 2 to MAX_ANSWERS answers and a correct index among them. */
    private static function choiceImports(array $choice): bool {
        $count = count($choice['answers']);
        return $count >= 2 && $count <= self::MAX_ANSWERS
            && $choice['correctIndex'] !== null && $choice['correctIndex'] < $count;
    }

    /**
     * "answers, number, explanation": the second-last field as the number of the correct answer,
     * the last field as the explanation; null when the second-last field is no such number.
     *
     * @param list<string> $fields
     * @return array{answers: list<string>, correctIndex: int, explanation: string|null}|null
     */
    private static function csvChoiceWithExplanation(array $fields): ?array {
        $secondLastIdx = count($fields) - 2;
        if ($secondLastIdx < 2 || !self::isCorrectNumber(trim($fields[$secondLastIdx]), $secondLastIdx - 1)) {
            return null;
        }
        return [
            'answers' => self::cleanAnswers(array_slice($fields, 1, $secondLastIdx - 1)),
            'correctIndex' => (int)trim($fields[$secondLastIdx]) - 1,
            'explanation' => self::optionalCsvText($fields[$secondLastIdx + 1]),
        ];
    }

    /**
     * The reading of every version before 5.18.0: the last field as the number, then the
     * second-last (the last field is the explanation), then the last field as the text of one
     * of the answers.
     *
     * @param list<string> $fields
     * @return array{answers: list<string>, correctIndex: int|null, explanation: string|null}
     */
    private static function csvChoiceAsBefore(array $fields): array {
        $lastIdx = count($fields) - 1;
        $secondLastIdx = $lastIdx - 1;
        $answerTexts = [];
        $correctIndex = null;
        $explanation = null;
        if ($lastIdx >= 2) {
            $possibleCorrect = trim($fields[$lastIdx]);
            if (self::isCorrectNumber($possibleCorrect, $lastIdx - 1)) {
                $correctIndex = (int)$possibleCorrect - 1;
                $answerTexts = array_slice($fields, 1, $lastIdx - 1);
            } elseif ($secondLastIdx >= 2) {
                $possibleCorrect2 = trim($fields[$secondLastIdx]);
                if (self::isCorrectNumber($possibleCorrect2, $secondLastIdx - 1)) {
                    $correctIndex = (int)$possibleCorrect2 - 1;
                    $answerTexts = array_slice($fields, 1, $secondLastIdx - 1);
                    $explanation = self::optionalCsvText($fields[$lastIdx]);
                } else {
                    $answerTexts = array_slice($fields, 1, $lastIdx);
                    $correctText = strtolower($possibleCorrect);
                    foreach ($answerTexts as $i => $at) {
                        if (strtolower(trim($at)) === $correctText) {
                            $correctIndex = $i;
                            break;
                        }
                    }
                    if ($correctIndex !== null) {
                        array_pop($answerTexts);
                    }
                }
            }
        }
        return ['answers' => self::cleanAnswers($answerTexts), 'correctIndex' => $correctIndex, 'explanation' => $explanation];
    }

    /**
     * What one CSV record is: an open question, a single-choice question, or the reason it is
     * refused (an error code, see importCsv()). Answer texts are not cut here.
     *
     * @param list<string> $fields
     * @param array{width: int, correct: int}|null $columns
     * @return array{error: string}|array{type: 'open', text: string, model: string}|array{type: 'single', text: string, answers: list<string>, correctIndex: int, explanation: string|null, ambiguous: bool}
     */
    private static function csvRecord(array $fields, ?array $columns = null): array {
        $text = trim($fields[0] ?? '');
        if ($text === '') {
            return ['error' => 'emptyText'];
        }
        if (mb_strlen($text) > 5000) {
            return ['error' => 'textTooLong'];
        }
        // Open-question format: question,model_answer,open (3 fields)
        if (count($fields) === 3 && mb_strtolower(trim($fields[2])) === 'open') {
            $model = trim($fields[1]);
            return $model === '' ? ['error' => 'emptyModel'] : ['type' => 'open', 'text' => $text, 'model' => $model];
        }
        // MC format: minimum question + 2 answers + correct index
        if (count($fields) < 4) {
            return ['error' => 'notEnoughFields'];
        }
        $choice = self::csvChoice($fields, $columns);
        if (count($choice['answers']) < 2) {
            return ['error' => 'needTwoAnswers'];
        }
        if (count($choice['answers']) > self::MAX_ANSWERS) {
            return ['error' => 'maxAnswers'];
        }
        if ($choice['correctIndex'] === null || $choice['correctIndex'] >= count($choice['answers'])) {
            return ['error' => 'noCorrect'];
        }
        return ['type' => 'single', 'text' => $text, 'answers' => $choice['answers'], 'correctIndex' => $choice['correctIndex'], 'explanation' => $choice['explanation'], 'ambiguous' => isset($choice['ambiguous'])];
    }

    /** The translated message of a csvRecord() error code. */
    private function csvRecordError(string $code, int $line): string {
        return match ($code) {
            'emptyText' => $this->l10n->t('Line %s: Empty question text', [$line]),
            'textTooLong' => $this->l10n->t('Line %s: Question text too long (max 5000)', [$line]),
            'emptyModel' => $this->l10n->t('Line %s: Empty model answer for open question', [$line]),
            'notEnoughFields' => $this->l10n->t('Line %s: Not enough fields (need: question, answers, correct number)', [$line]),
            'needTwoAnswers' => $this->l10n->t('Line %s: Need at least 2 answers', [$line]),
            'maxAnswers' => $this->l10n->t('Line %s: Maximum 8 answers', [$line]),
            default => $this->l10n->t('Line %s: Could not determine correct answer — use a number (1-N) to indicate which answer is correct', [$line]),
        };
    }

    /**
     * Text of a scalar JSON value: strings, integers and floats become trimmed text
     * ("difficulty": 3 → "3"); null, booleans, arrays and objects become ''. The file is
     * declare(strict_types=1), so trim() on an int threw a TypeError that turned a whole file
     * into a 500 (GitHub #34).
     */
    private static function scalarText(mixed $value): string {
        return PoolJsonFormat::scalarText($value);
    }

    private static function optionalText(mixed $value): ?string {
        $text = self::scalarText($value);
        return $text === '' ? null : $text;
    }

    /**
     * Question type: type > question_type > typ, lower-cased. `question_type` is the key of the
     * documented pool format (docs/import-pool-workflow.md) and of the dialog's own help text.
     */
    private static function typeFrom(array $item): ?string {
        $type = strtolower(self::scalarText($item['type'] ?? $item['question_type'] ?? $item['typ'] ?? null));
        if ($type === '') {
            return null;
        }
        // A choice name (multiple_choice) is single here; importJson() makes a question with
        // several correct answers multi, as for any single.
        if (in_array($type, QuestionService::CHOICE_TYPE_NAMES, true)) {
            return 'single';
        }
        return QuestionService::TYPE_ALIASES[$type] ?? $type; // historical names (true_false, multiple)
    }

    /**
     * Question text of a JSON item: text > frage > question > question_text for a multiple-choice
     * or open question; a PBQ reads question_text first (its own documented key), then the same
     * keys. Both paths accept the same set, so a key that works for one works for the other.
     */
    private static function questionTextFrom(array $item, bool $pbq = false): string {
        $keys = $pbq ? ['question_text', 'text', 'frage', 'question'] : ['text', 'frage', 'question', 'question_text'];
        foreach ($keys as $key) {
            if (isset($item[$key])) {
                return self::scalarText($item[$key]);
            }
        }
        return '';
    }

    /**
     * The item's own answer list under any accepted key (answers > antworten > options > choices),
     * as given in the file; null when there is none.
     */
    private static function rawAnswersFrom(array $item): mixed {
        return $item['answers'] ?? $item['antworten'] ?? $item['options'] ?? $item['choices'] ?? null;
    }

    /** Correct flag of one answer object (is_correct > korrekt > correct > richtig). */
    private static function answerFlag(array $answer): bool {
        return filter_var($answer['is_correct'] ?? $answer['korrekt'] ?? $answer['correct'] ?? $answer['richtig'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Whether the item marks several answers correct — more than one answer object flagged true
     * (blank answers do not count), or a question-level marker list with more than one distinct
     * value. That is a multiple-choice question, so `_meta.default_question_type` does not
     * apply to it — whichever type the default names, pbq included (the same rule as
     * ImportPoolJsonCommand::resolveQuestionType()).
     */
    private static function marksSeveralCorrect(array $item): bool {
        $raw = self::rawAnswersFrom($item);
        $flagged = 0;
        foreach (is_array($raw) ? $raw : [] as $a) {
            if (is_array($a) && self::scalarText($a['text'] ?? null) !== '' && self::answerFlag($a)) {
                $flagged++;
            }
        }
        if ($flagged > 1) {
            return true;
        }
        [$marker] = self::correctMarkerFrom($item);
        return is_array($marker) && count(array_unique(array_map(static fn ($v): string => self::scalarText($v), $marker))) > 1;
    }

    /**
     * Normalize a JSON question item from various formats to our canonical format.
     *
     * Question text: see questionTextFrom(). Explanation: explanation > erklaerung.
     * Answers: answers > antworten > options > choices — each entry either an object
     * ({"text": …, "is_correct"|"korrekt"|"correct"|"richtig": bool}) or a plain string/number.
     * A keyed object ({"A": "…", "B": "…"}) is read in order; its keys become answer labels.
     * A list of more than MAX_RAW_ANSWERS entries is refused (it would only be cut to
     * MAX_ANSWERS anyway, and matching markers against it is work per entry).
     *
     * Which answers are correct, when no answer object carries a true flag, comes from the
     * question itself (see resolveCorrectMarker()): correct > correct_answer > answer >
     * correct_index (0-based) or correct_number (1-based). Per-answer flags win: if any
     * answer is flagged true, the question-level marker is not read.
     *
     * $defaultType is the file's `_meta.default_question_type`: it applies only to an item
     * without its own type, and not when the item marks several answers correct (that is a
     * multiple-choice question) — the same order as ImportPoolJsonCommand::resolveQuestionType().
     *
     * Returns null and appends a message to $errors when the item cannot be imported.
     */
    private function normalizeJsonItem(array $item, int $num, array &$errors, ?string $defaultType = null): ?array {
        $text = self::questionTextFrom($item);
        if ($text === '') {
            $errors[] = $this->l10n->t('Item %s: Missing question text', [$num]);
            return null;
        }

        $explanation = self::optionalText($item['explanation'] ?? $item['erklaerung'] ?? null);
        $difficulty = PoolJsonFormat::difficulty($item);
        $type = self::typeFrom($item);

        $rawAnswers = self::rawAnswersFrom($item) ?? [];
        if (!is_array($rawAnswers)) {
            $errors[] = $this->l10n->t('Item %s: Answers must be a list', [$num]);
            return null;
        }
        if (count($rawAnswers) > self::MAX_RAW_ANSWERS) {
            $errors[] = $this->l10n->t('Item %1$s: More than %2$s answers — question skipped', [$num, self::MAX_RAW_ANSWERS]);
            return null;
        }

        $keyed = !array_is_list($rawAnswers);
        $answers = [];
        $positions = []; // position in the file's list → index in $answers (blank answers are dropped)
        $labels = [];    // upper-cased key of a keyed options object → index in $answers
        $byText = [];    // lower-cased answer text → index of its first occurrence in $answers
        $flagged = false;
        $position = 0;
        foreach ($rawAnswers as $key => $a) {
            $pos = $position++;
            if (is_array($a)) {
                $aText = self::scalarText($a['text'] ?? null);
                $isCorrect = self::answerFlag($a);
            } else {
                $aText = self::scalarText($a);
                $isCorrect = false;
            }
            if ($aText === '') {
                continue;
            }
            $positions[$pos] = count($answers);
            // json_decode turns {"1": …, "2": …} into int keys; they are labels all the same.
            if ($keyed && trim((string)$key) !== '') {
                $labels[mb_strtoupper(trim((string)$key))] = count($answers);
            }
            $byText[mb_strtolower($aText)] ??= count($answers);
            $flagged = $flagged || $isCorrect;
            $answers[] = [
                'text' => $aText,
                'is_correct' => $isCorrect,
            ];
        }

        [$marker, $oneBased] = self::correctMarkerFrom($item);

        if ($type === null && $defaultType !== null && !self::marksSeveralCorrect($item)) {
            $type = $defaultType;
        }

        // A type the app does not know skips the item instead of silently becoming single or
        // multi — the same rule as the pool import (GitHub #34).
        if ($type !== null && !in_array($type, QuestionService::QUESTION_TYPES, true)) {
            $errors[] = $this->l10n->t('Item %1$s: Unknown question type \'%2$s\' (valid: %3$s) — question skipped', [
                $num, mb_substr($type, 0, 80), implode(', ', QuestionService::QUESTION_TYPES),
            ]);
            return null;
        }

        // Open question without an answer list: the model answer may be given as "answer": "…".
        if ($type === 'open' && $answers === [] && self::scalarText($marker) !== '') {
            $answers[] = ['text' => self::scalarText($marker), 'is_correct' => true];
            $marker = null;
        }

        if (!$flagged && $marker !== null && $type !== 'open') {
            $correct = self::resolveCorrectMarker($marker, $oneBased, count($answers), $positions, $labels, $byText);
            if (is_string($correct)) {
                $shown = mb_substr(is_array($marker) ? implode(', ', array_map(static fn ($v): string => self::scalarText($v), $marker)) : self::scalarText($marker), 0, 80);
                $errors[] = match ($correct) {
                    'duplicate' => $this->l10n->t('Item %1$s: Correct answer "%2$s" names the same answer twice — list each correct answer once (a 0/1 list per answer is not supported)', [$num, $shown]),
                    'too_many' => $this->l10n->t('Item %1$s: Correct answer "%2$s" names more answers than the question has', [$num, $shown]),
                    default => $this->l10n->t('Item %1$s: Correct answer "%2$s" matches no answer — numbers count from 0 (0 = first answer, or use correct_number to count from 1), letters from A, or give the exact answer text', [$num, $shown]),
                };
                return null;
            }
            foreach ($correct as $i) {
                $answers[$i]['is_correct'] = true;
            }
        }

        // GitHub #66: rich feedback; per-option feedback by the position the answer is stored at.
        $rich = RichFeedbackFormat::fromItem($item, $positions, array_map(static fn (array $a): bool => $a['is_correct'], $answers));
        if ($type === 'open') {
            $rich['option_feedback'] = [];
        }

        return [
            'text' => $text,
            'answers' => $answers,
            'explanation' => $explanation,
            'difficulty' => $difficulty,
            'type' => $type,
            'rich' => $rich,
            // file answer index → index in 'answers', for the answer translations
            'positions' => $positions,
        ] + self::metadataFrom($item);
    }

    /**
     * Rich feedback (GitHub #66) of a normalized item: refuses the item when a field is too long
     * (the editor's limit, RichFeedbackFormat), drops per-option feedback beyond the imported
     * answers and reports what was left out. Returns false when the item is skipped.
     *
     * @param array<string, mixed> $item from normalizeJsonItem(), or a PBQ item with 'rich'
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    private function prepareRichFeedback(array &$item, int $num, int $answerCount, array &$errors, array &$warnings): bool {
        $rich = $item['rich'];
        $rich['option_feedback'] = array_values(array_filter(
            $rich['option_feedback'],
            static fn (array $o): bool => $o['position'] < $answerCount
        ));
        try {
            $item['rich_feedback'] = RichFeedbackFormat::normalize([
                'hint' => $rich['hint'],
                'background_fact' => $rich['background_fact'],
                'key_takeaway' => $rich['key_takeaway'],
                'option_feedback' => $rich['option_feedback'],
            ]);
        } catch (\InvalidArgumentException $e) {
            $errors[] = $this->l10n->t('Item %s: A feedback field is too long — question skipped', [$num]);
            return false;
        }
        if ($rich['dropped_languages'] !== []) {
            $warnings[] = $this->l10n->t('Item %1$s: Feedback texts in %2$s were not imported — one language per question', [$num, implode(', ', $rich['dropped_languages'])]);
        }
        if ($rich['verdict_mismatches'] > 0) {
            $warnings[] = $this->l10n->t('Item %s: A "verdict" in feedback_per_option contradicts the marked correct answers — the marked answers count', [$num]);
        }
        if ($rich['unmatched'] > 0) {
            $warnings[] = $this->l10n->t('Item %s: Feedback for an answer option the question does not have was left out', [$num]);
        }
        return true;
    }

    /** @param array<string, mixed> $rich from RichFeedbackFormat::normalize() */
    private static function applyRichFeedback(Question $question, array $rich): void {
        $question->setHint($rich['hint'] ?? null);
        $question->setBackgroundFact($rich['background_fact'] ?? null);
        $question->setKeyTakeaway($rich['key_takeaway'] ?? null);
        $question->setOptionFeedback(RichFeedbackFormat::encodeOptions($rich['option_feedback'] ?? []));
    }

    /**
     * Metadata fields of a question item under any accepted key (PoolJsonFormat aliases),
     * in the canonical keys applyQuestionMetadata() reads.
     *
     * @return array<string, mixed>
     */
    private static function metadataFrom(array $item): array {
        return [
            'handbook_key' => PoolJsonFormat::fieldText($item, 'handbook_key'),
            'handbook_title' => PoolJsonFormat::fieldText($item, 'handbook_title'),
            'exam_key' => PoolJsonFormat::fieldText($item, 'exam_key'),
            'chapter_key' => PoolJsonFormat::fieldText($item, 'chapter_key'),
            'chapter_title' => PoolJsonFormat::fieldText($item, 'chapter_title'),
            'chapter_order' => PoolJsonFormat::chapterOrder($item),
            'scenario' => self::scenarioFrom($item),
            // 5.18.0: written by the export; the same rule as PoolBulkImportService::prepareQuestion().
            'instructor_note' => is_string($item['instructor_note'] ?? null) && trim($item['instructor_note']) !== '' ? $item['instructor_note'] : null,
            'note_visible' => filter_var($item['note_visible'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * The question-level "which answer is correct" value, if any, and whether its numbers count
     * from 1. Booleans are ignored ("correct": true on a question names no answer).
     *
     * @return array{0: mixed, 1: bool}
     */
    private static function correctMarkerFrom(array $item): array {
        foreach (['correct', 'correct_answer', 'answer', 'correct_index'] as $key) {
            if (isset($item[$key]) && !is_bool($item[$key])) {
                return [$item[$key], false];
            }
        }
        if (isset($item['correct_number']) && !is_bool($item['correct_number'])) {
            return [$item['correct_number'], true];
        }
        return [null, false];
    }

    /**
     * Resolve a question-level correct marker to answer indices. An array names several correct
     * answers (multiple choice). Returns the reason instead when it cannot be used:
     *  - 'unmatched': a value matches no answer;
     *  - 'too_many':  the list has more entries than the question has answers;
     *  - 'duplicate': two values name the same answer — e.g. a 0/1 mask per answer
     *    ([1, 0, 1, 0]), which used to be read as "answers 1 and 0" and marked a and b.
     *
     * Each value is matched in this order, first hit wins:
     *  1. exact answer text (trimmed, case-insensitive) — first, because "A" or "2" can be a
     *     real answer text, and reading it as a letter or index would mark the wrong answer;
     *  2. the key of a keyed options object ({"A": "…", "B": "…"} or {"1": "…", "2": "…"}) —
     *     a JSON number is matched against these keys before it is read as a position;
     *  3. a single letter A, B, C … (also "B)", "(B)", "B." or "b") — A is the first answer;
     *  4. a whole number (JSON number or digit-only string) as a position in the file's list.
     *
     * Numbers are 0-based (0 = first answer) under correct / correct_answer / answer /
     * correct_index, and 1-based only under correct_number. There is deliberately no guessing
     * (such as "no 0 present and the maximum equals the count, so it must be 1-based"): a guess
     * flips silently between files, and an off-by-one import marks a wrong answer as correct
     * without any error. 0-based is the convention of JSON arrays and of what AI tools emit for
     * "options + answer index"; the name correct_number matches the 1-based correct_number of
     * the CSV format. An index past the end is an error that names the rule.
     *
     * The indices refer to the full answer list; importJson() refuses the item when one of them
     * lies past MAX_ANSWERS, where the list is cut.
     *
     * @param array<int, int> $positions position in the file's list → index in $answers
     * @param array<string, int> $labels upper-cased option key → index in $answers
     * @param array<string, int> $byText lower-cased answer text → index in $answers
     * @return list<int>|'unmatched'|'too_many'|'duplicate'
     */
    private static function resolveCorrectMarker(mixed $marker, bool $oneBased, int $answerCount, array $positions, array $labels, array $byText): array|string {
        $values = is_array($marker) ? array_values($marker) : [$marker];
        if ($values === []) {
            return 'unmatched';
        }
        if (count($values) > $answerCount) {
            return 'too_many';
        }
        $result = [];
        foreach ($values as $value) {
            $index = self::resolveOneMarker($value, $oneBased, $positions, $labels, $byText);
            if ($index === null) {
                return 'unmatched';
            }
            if (in_array($index, $result, true)) {
                return 'duplicate';
            }
            $result[] = $index;
        }
        return $result;
    }

    /**
     * @param array<int, int> $positions
     * @param array<string, int> $labels
     * @param array<string, int> $byText
     */
    private static function resolveOneMarker(mixed $value, bool $oneBased, array $positions, array $labels, array $byText): ?int {
        if (is_float($value) && floor($value) === $value) {
            $value = (int)$value;
        }
        if (is_int($value)) {
            // Keyed options ({"1": "a", "2": "b"}): a number that is a key names that option.
            return $labels[(string)$value] ?? $positions[$oneBased ? $value - 1 : $value] ?? null;
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $needle = mb_strtolower(trim($value));
        if (isset($byText[$needle])) {
            return $byText[$needle];
        }
        $upper = mb_strtoupper(trim($value));
        if (isset($labels[$upper])) {
            return $labels[$upper];
        }
        if (preg_match('/^\(?([A-Z])[).:]?$/', $upper, $m) === 1) {
            return $positions[ord($m[1]) - ord('A')] ?? null;
        }
        if (ctype_digit(trim($value))) {
            $n = (int)trim($value);
            return $positions[$oneBased ? $n - 1 : $n] ?? null;
        }
        return null;
    }

    /**
     * Turn a decoded JSON document into the list of question items, or return an error message.
     *
     * Accepted: a bare list; {questions|fragen|items: [...]}; the documented pool format
     * {_meta, pools: [{…, questions: [...]}]} with exactly one pool (the dialog imports into one
     * existing pool, so several pools are refused, never merged); a single question object.
     *
     * Returns the list and the pool object it came from ([] when the file has no pool), whose
     * chapter fields fill the questions (PoolJsonFormat::applyPoolDefaults()).
     *
     * @return array{0: list<mixed>, 1: array<mixed>}|string
     */
    private function questionListFrom(array $data): array|string {
        $pool = [];
        $list = null;
        foreach (['questions', 'fragen', 'items'] as $key) {
            if (isset($data[$key]) && is_array($data[$key])) {
                $list = $data[$key];
                break;
            }
        }
        if ($list === null && isset($data['pools']) && is_array($data['pools'])) {
            $count = count($data['pools']);
            if ($count === 0) {
                return $this->l10n->t('The file contains no pools — expected a list of questions');
            }
            if ($count > 1) {
                return $this->l10n->t('The file contains %s pools, but this dialog imports into one pool. Import them one at a time, or create all pools at once with "occ learning:import-pool-json"', [$count]);
            }
            $pool = reset($data['pools']);
            if (!is_array($pool) || !isset($pool['questions']) || !is_array($pool['questions'])) {
                return $this->l10n->t('Expected a list of questions');
            }
            $list = $pool['questions'];
        }
        if ($list === null && !array_is_list($data)) {
            foreach (['text', 'question', 'frage', 'question_text'] as $key) {
                if (isset($data[$key])) {
                    $list = [$data];
                    break;
                }
            }
        }
        $list ??= $data;
        if (!array_is_list($list)) {
            return $this->l10n->t('Expected a list of questions');
        }
        if ($list === []) {
            return $this->l10n->t('No questions found in the JSON');
        }
        return [$list, $pool];
    }

    /**
     * Scenario / info text shown before the question (Codeberg #10).
     * Accepts scenario > szenario > context > info; keeps line breaks.
     * Never truncated: callers reject an item whose scenario is too long (scenarioTooLong()),
     * because a cut-off case can drop exactly the fact the question depends on.
     */
    private static function scenarioFrom(array $item): ?string {
        $raw = $item['scenario'] ?? $item['szenario'] ?? $item['context'] ?? $item['info'] ?? null;
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        return trim($raw);
    }

    private function scenarioTooLong(array $item, int $num, array &$errors): bool {
        $scenario = self::scenarioFrom($item);
        if ($scenario === null || mb_strlen($scenario) <= QuestionService::SCENARIO_MAX_LENGTH) {
            return false;
        }
        $errors[] = $this->l10n->t('Item %1$s: Scenario longer than %2$s characters — question skipped', [$num, QuestionService::SCENARIO_MAX_LENGTH]);
        return true;
    }

    private function applyQuestionMetadata(Question $question, array $item): void {
        // scalarText, not (string): an array here was "Array to string conversion" plus the text "Array".
        $limited = static function (mixed $value, int $max): ?string {
            $text = self::scalarText($value);
            return $text === '' ? null : mb_substr($text, 0, $max);
        };
        $question->setHandbookKey($limited($item['handbook_key'] ?? null, 64));
        $question->setHandbookTitle($limited($item['handbook_title'] ?? null, 255));
        $question->setExamKey($limited($item['exam_key'] ?? null, 64));
        $question->setChapterKey($limited($item['chapter_key'] ?? null, 64));
        $question->setChapterTitle($limited($item['chapter_title'] ?? null, 255));
        // Valid only from 1 to 9999; outside it is dropped, not a failed insert (one rule for all importers).
        $question->setChapterOrder(PoolJsonFormat::chapterOrder($item));
        $question->setScenario(self::scenarioFrom($item));
        $question->setInstructorNote($item['instructor_note'] ?? null);
        $question->setNoteVisible((bool)($item['note_visible'] ?? false));
    }

    /**
     * Extract optional import metadata from JSON wrapper.
     */
    private function extractImportMeta(array $data): array {
        if (!isset($data['_meta']) || !is_array($data['_meta'])) {
            return [];
        }
        $meta = [];
        if (isset($data['_meta']['source'])) {
            $source = self::scalarText($data['_meta']['source']);
            if ($source !== '') {
                $meta['source'] = mb_substr($source, 0, 255);
            }
        }
        if (isset($data['_meta']['license'])) {
            $license = self::scalarText($data['_meta']['license']);
            if ($license !== '') {
                $meta['license'] = mb_substr($license, 0, 120);
            }
        }
        return $meta;
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 5, period: 60)]
    public function importCsv(int $poolId, string $csvData): DataResponse {
        if (!$this->canEditPool($poolId)) {
            return new DataResponse(['error' => $this->l10n->t('No edit access to this pool')], Http::STATUS_FORBIDDEN);
        }

        $csvData = $this->normalizeText($csvData);

        $maxBytes = $this->getMaxImportBytes();
        if (strlen($csvData) > $maxBytes) {
            return new DataResponse(['error' => $this->l10n->t('CSV data too large (max %s MB)', [(int)($maxBytes / 1024 / 1024)])], Http::STATUS_BAD_REQUEST);
        }

        // Records, not physical lines: "Line N" in the messages and the 500 limit count questions.
        // The header is not a question and does not count toward the limit; readCsv() leaves it out.
        $csv = self::readCsv($csvData);
        $lines = $csv['records'];
        if ($csv['header'] === null && empty($lines)) {
            return new DataResponse(['error' => $this->l10n->t('No data to import')], Http::STATUS_BAD_REQUEST);
        }

        if (count($lines) > self::MAX_ITEMS) {
            return new DataResponse(['error' => $this->l10n->t('Maximum 500 items per import')], Http::STATUS_BAD_REQUEST);
        }

        $imported = 0;
        $errors = [];
        $warnings = [];

        $this->db->beginTransaction();
        try {
            foreach ($lines as $lineNum => $fields) {
                $line = $lineNum + 1;
                $record = self::csvRecord($fields, $csv['columns']);
                if (isset($record['error'])) {
                    $errors[] = $this->csvRecordError($record['error'], $line);
                    continue;
                }
                $questionText = $record['text'];

                if ($record['type'] === 'open') {
                    $modelAnswer = $record['model'];
                    if (mb_strlen($modelAnswer) > self::MAX_ANSWER_LENGTH) {
                        $modelAnswer = mb_substr($modelAnswer, 0, self::MAX_ANSWER_LENGTH);
                        $warnings[] = $this->l10n->t('Line %s: Answer text truncated to 2000 chars', [$line]);
                    }
                    $question = new Question();
                    $question->setPoolId($poolId);
                    $question->setUserId($this->userId);
                    $question->setText($questionText);
                    $question->setQuestionType('open');
                    $question = $this->questionMapper->createOrUpdate($question);

                    $answer = new Answer();
                    $answer->setQuestionId($question->getId());
                    $answer->setText($modelAnswer);
                    $answer->setIsCorrect(true);
                    $answer->setPosition(0);
                    $this->answerMapper->createOrUpdate($answer);

                    $imported++;
                    continue;
                }

                $answerTexts = $record['answers'];
                $explanation = $record['explanation'];
                if ($record['ambiguous']) {
                    $warnings[] = $this->l10n->t('Line %1$s: Ambiguous numbers — read as correct answer %2$s without explanation; if the last number is an explanation, add a header row with a "correct" column', [$line, $record['correctIndex'] + 1]);
                }
                $csvQuestionType = 'single';
                $correctIndices = [$record['correctIndex']];

                $question = new Question();
                $question->setPoolId($poolId);
                $question->setUserId($this->userId);
                $question->setText($questionText);
                $question->setExplanation($explanation);
                $question->setQuestionType($csvQuestionType);
                $question = $this->questionMapper->createOrUpdate($question);

                $truncated = false;
                foreach ($answerTexts as $i => $answerText) {
                    if (mb_strlen($answerText) > self::MAX_ANSWER_LENGTH) {
                        $answerText = mb_substr($answerText, 0, self::MAX_ANSWER_LENGTH);
                        $truncated = true;
                    }
                    $answer = new Answer();
                    $answer->setQuestionId($question->getId());
                    $answer->setText($answerText);
                    $answer->setIsCorrect(in_array($i, $correctIndices));
                    $answer->setPosition($i);
                    $this->answerMapper->createOrUpdate($answer);
                }
                if ($truncated) {
                    $warnings[] = $this->l10n->t('Line %s: Answer text truncated to 2000 chars', [$line]);
                }

                $imported++;
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            \OCP\Server::get(\Psr\Log\LoggerInterface::class)->error('CSV import failed: ' . get_class($e) . ': ' . $e->getMessage());
            return new DataResponse(['error' => $this->l10n->t('Import failed due to a server error')], Http::STATUS_INTERNAL_SERVER_ERROR);
        }

        $response = [
            'imported' => $imported,
            'errors' => $errors,
            'total_lines' => count($lines)
        ];
        if (!empty($warnings)) {
            $response['warnings'] = $warnings;
        }
        return new DataResponse($response, $imported > 0 ? Http::STATUS_CREATED : Http::STATUS_BAD_REQUEST);
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 5, period: 60)]
    public function importJson(int $poolId, string $jsonData): DataResponse {
        if (!$this->canEditPool($poolId)) {
            return new DataResponse(['error' => $this->l10n->t('No edit access to this pool')], Http::STATUS_FORBIDDEN);
        }

        $jsonData = $this->normalizeText($jsonData);

        $maxBytes = $this->getMaxImportBytes();
        if (strlen($jsonData) > $maxBytes) {
            return new DataResponse(['error' => $this->l10n->t('JSON data too large (max %s MB)', [(int)($maxBytes / 1024 / 1024)])], Http::STATUS_BAD_REQUEST);
        }

        $data = json_decode($jsonData, true);
        if (!is_array($data)) {
            return new DataResponse(['error' => $this->l10n->t('Invalid JSON — check for missing brackets, commas, or quotes')], Http::STATUS_BAD_REQUEST);
        }

        $importMeta = $this->extractImportMeta($data);
        $fileMeta = isset($data['_meta']) && is_array($data['_meta']) ? $data['_meta'] : [];
        $defaultType = PoolJsonFormat::defaultQuestionType($fileMeta);

        // Shape errors are answered with `error` only: the dialog shows `errors` when the key is
        // present, and an empty list there would show the user nothing.
        $shape = $this->questionListFrom($data);
        if (is_string($shape)) {
            return new DataResponse(['error' => $shape], Http::STATUS_BAD_REQUEST);
        }
        $poolObject = $shape[1] !== [] ? $shape[1] : $data;
        [$data, $sourcePool] = $shape;

        if (count($data) > self::MAX_ITEMS) {
            return new DataResponse(['error' => $this->l10n->t('Maximum 500 items per import')], Http::STATUS_BAD_REQUEST);
        }

        $imported = 0;
        $errors = [];
        $warnings = [];
        $omittedMedia = PoolBulkImportService::omittedMediaWarning($fileMeta, $this->l10n);
        if ($omittedMedia !== null) {
            $warnings[] = $omittedMedia;
        }
        $isExport = PoolJsonFormat::isExport($fileMeta);
        $ignoredPoolFields = $isExport ? self::poolFieldsIn($poolObject) : [];
        if ($ignoredPoolFields !== []) {
            $warnings[] = $this->l10n->t('The pool fields of the file (%s) were not applied: this import adds the questions to the open pool and leaves its name and settings as they are. To create a pool from the file, use "Import pools" in the Pools tab.', [implode(', ', $ignoredPoolFields)]);
        }

        $this->db->beginTransaction();
        try {
            $num = 0;
            foreach ($data as $index => $rawItem) {
                $num++;

                if (!is_array($rawItem)) {
                    $errors[] = $this->l10n->t('Item %s: Not a valid object', [$num]);
                    continue;
                }

                // Pool chapter fields and _meta defaults, where the question has no own value —
                // the same rule as occ learning:import-pool-json. A learning-pool/2 question
                // carries its own values: no defaults (as PoolBulkImportService), and the warning
                // above says the pool fields are not applied.
                if (!$isExport) {
                    $rawItem = PoolJsonFormat::applyPoolDefaults($rawItem, $sourcePool, $fileMeta, $index);
                }

                // PBQ items have their own import path. A pbq default, like any default type,
                // does not apply to an item that marks several answers correct.
                $pbqByDefault = $defaultType === 'pbq' && !self::marksSeveralCorrect($rawItem);
                if ((self::typeFrom($rawItem) ?? ($pbqByDefault ? 'pbq' : null)) === 'pbq') {
                    $imported += $this->importPbqItem($poolId, $rawItem, $num, $errors, $warnings);
                    continue;
                }

                // Normalize field names from any supported format
                $item = $this->normalizeJsonItem($rawItem, $num, $errors, $defaultType === 'pbq' ? null : $defaultType);
                if ($item === null) {
                    continue;
                }
                if ($this->scenarioTooLong($item, $num, $errors)) {
                    continue;
                }
                // Open questions keep no option feedback; the others are cut to the answers kept below.
                if (!$this->prepareRichFeedback($item, $num, $item['type'] === 'open' ? 0 : min(count($item['answers']), self::MAX_ANSWERS), $errors, $warnings)) {
                    continue;
                }

                if (mb_strlen($item['text']) > 5000) {
                    $item['text'] = mb_substr($item['text'], 0, 5000);
                    $warnings[] = $this->l10n->t('Item %s: Question text truncated to 5000 chars', [$num]);
                }

                // Open-question type
                if ($item['type'] === 'open') {
                    if (empty($item['answers'])) {
                        $errors[] = $this->l10n->t('Item %s: Open question needs at least 1 answer', [$num]);
                        continue;
                    }
                    $modelText = $item['answers'][0]['text'];
                    if (mb_strlen($modelText) > self::MAX_ANSWER_LENGTH) {
                        $modelText = mb_substr($modelText, 0, self::MAX_ANSWER_LENGTH);
                        $warnings[] = $this->l10n->t('Item %s: Answer text truncated to 2000 chars', [$num]);
                    }
                    $question = new Question();
                    $question->setPoolId($poolId);
                    $question->setUserId($this->userId);
                    $question->setText($item['text']);
                    $question->setExplanation($item['explanation']);
                    $question->setDifficulty($item['difficulty']);
                    $question->setQuestionType('open');
                    $this->applyQuestionMetadata($question, $item);
                    self::applyRichFeedback($question, $item['rich_feedback']);
                    $question = $this->questionMapper->createOrUpdate($question);

                    $answer = new Answer();
                    $answer->setQuestionId($question->getId());
                    $answer->setText($modelText);
                    $answer->setIsCorrect(true);
                    $answer->setPosition(0);
                    $answer = $this->answerMapper->createOrUpdate($answer);

                    $this->storeTranslations($rawItem, true, $item['positions'], [$answer], $question, $num, $warnings);
                    $imported++;
                    continue;
                }

                if (count($item['answers']) < 2) {
                    $errors[] = $this->l10n->t('Item %s: Need at least 2 answers', [$num]);
                    continue;
                }

                if (count($item['answers']) > self::MAX_ANSWERS) {
                    // A correct answer in the part that is cut off: cutting would leave a wrong
                    // answer marked (the first, by default) or turn multi into single.
                    $cutOff = array_slice($item['answers'], self::MAX_ANSWERS);
                    if (array_filter($cutOff, static fn (array $a): bool => $a['is_correct']) !== []) {
                        $errors[] = $this->l10n->t('Item %1$s: A correct answer comes after answer %2$s, but only the first %2$s answers are imported — question skipped', [$num, self::MAX_ANSWERS]);
                        continue;
                    }
                    $item['answers'] = array_slice($item['answers'], 0, self::MAX_ANSWERS);
                    $warnings[] = $this->l10n->t('Item %s: Truncated to 8 answers', [$num]);
                }

                $correctCount = 0;
                foreach ($item['answers'] as $a) {
                    if ($a['is_correct']) $correctCount++;
                }

                // Only reached when the file names no correct answer at all: a named one is
                // either marked by now or the item was refused above / in normalizeJsonItem().
                if ($correctCount === 0) {
                    // The order of the answers says nothing about the solution, so none is guessed.
                    $errors[] = $this->l10n->t('Item %s: No correct answer marked — question skipped', [$num]);
                    continue;
                }

                // An explicit multi stays multi with one correct answer (an export writes it so).
                $questionType = $correctCount > 1 || $item['type'] === 'multi' ? 'multi' : 'single';

                // Validate ALL answer texts BEFORE creating the question to prevent orphans
                $validatedAnswers = [];
                $hasInvalidAnswer = false;
                $truncated = false;
                foreach ($item['answers'] as $i => $answerData) {
                    $answerText = $answerData['text'];
                    if ($answerText === '') {
                        $errors[] = $this->l10n->t('Item %1$s: Empty answer text at position %2$s', [$num, $i + 1]);
                        $hasInvalidAnswer = true;
                        break;
                    }
                    if (mb_strlen($answerText) > self::MAX_ANSWER_LENGTH) {
                        $answerText = mb_substr($answerText, 0, self::MAX_ANSWER_LENGTH);
                        $truncated = true;
                    }
                    $validatedAnswers[] = [
                        'text' => $answerText,
                        'is_correct' => $answerData['is_correct'],
                        'position' => $i,
                    ];
                }
                if ($hasInvalidAnswer) {
                    continue;
                }
                if ($truncated) {
                    $warnings[] = $this->l10n->t('Item %s: Answer text truncated to 2000 chars', [$num]);
                }

                $question = new Question();
                $question->setPoolId($poolId);
                $question->setUserId($this->userId);
                $question->setText($item['text']);
                $question->setExplanation($item['explanation']);
                $question->setDifficulty($item['difficulty']);
                $question->setQuestionType($questionType);
                $this->applyQuestionMetadata($question, $item);
                self::applyRichFeedback($question, $item['rich_feedback']);
                $question = $this->questionMapper->createOrUpdate($question);

                $storedAnswers = [];
                foreach ($validatedAnswers as $va) {
                    $answer = new Answer();
                    $answer->setQuestionId($question->getId());
                    $answer->setText($va['text']);
                    $answer->setIsCorrect($va['is_correct']);
                    $answer->setPosition($va['position']);
                    $storedAnswers[] = $this->answerMapper->createOrUpdate($answer);
                }

                $this->storeTranslations($rawItem, false, $item['positions'], $storedAnswers, $question, $num, $warnings);
                $imported++;
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            \OCP\Server::get(\Psr\Log\LoggerInterface::class)->error('JSON import failed: ' . get_class($e) . ': ' . $e->getMessage());
            return new DataResponse(['error' => $this->l10n->t('Import failed due to a server error')], Http::STATUS_INTERNAL_SERVER_ERROR);
        }

        $response = [
            'imported' => $imported,
            'errors' => $errors,
            'total_items' => count($data)
        ];
        if (!empty($importMeta)) {
            $response['meta'] = $importMeta;
        }
        if (!empty($warnings)) {
            $response['warnings'] = $warnings;
        }
        return new DataResponse($response, $imported > 0 ? Http::STATUS_CREATED : Http::STATUS_BAD_REQUEST);
    }

    private function importPbqItem(int $poolId, array $item, int $num, array &$errors, array &$warnings): int {
        $text = self::questionTextFrom($item, true);
        if ($text === '') {
            $errors[] = $this->l10n->t('PBQ #%s: missing question_text', [$num]);
            return 0;
        }
        if ($this->scenarioTooLong($item, $num, $errors)) {
            return 0;
        }
        // GitHub #66: a PBQ has no answer options, so only hint, background and takeaway.
        $richItem = ['rich' => RichFeedbackFormat::fromItem($item, [])];
        if (!$this->prepareRichFeedback($richItem, $num, 0, $errors, $warnings)) {
            return 0;
        }

        $subtype = self::scalarText($item['subtype'] ?? $item['pbq_subtype'] ?? null);
        if (!in_array($subtype, PoolJsonFormat::PBQ_SUBTYPES, true)) {
            $errors[] = $this->l10n->t('PBQ #%1$s: invalid subtype \'%2$s\'', [$num, $subtype]);
            return 0;
        }

        $pbqConfig = PoolJsonFormat::pbqConfig($item);
        if ($pbqConfig === null) {
            $errors[] = $this->l10n->t('PBQ #%s: pbq_config must be an object', [$num]);
            return 0;
        }

        $question = new \OCA\Learning\Db\Question();
        $question->setPoolId($poolId);
        $question->setUserId($this->userId);
        $question->setText($text);
        $question->setExplanation(self::optionalText($item['explanation'] ?? null));
        $question->setQuestionType('pbq');
        $question->setPbqSubtype($subtype);
        $question->setPbqConfig(json_encode($pbqConfig));
        $question->setDifficulty(PoolJsonFormat::difficulty($item) ?? 'medium');
        $question->setReviewStatus('published');
        $this->applyQuestionMetadata($question, self::metadataFrom($item));
        self::applyRichFeedback($question, $richItem['rich_feedback']);

        $question = $this->questionMapper->createOrUpdate($question);
        // A PBQ has no answers: text, explanation, scenario, hint, background and takeaway only.
        $this->storeTranslations($item, true, [], [], $question, $num, $warnings);
        return 1;
    }

    /**
     * Store the translations of a question just saved (format of the pool export:
     * "translations" on the question and on each answer), checked and stored as
     * PoolBulkImportService does it. One that cannot be stored becomes a warning; the question
     * stays imported.
     *
     * @param array<mixed> $rawItem the item as read from the file
     * @param array<int, int> $positions file answer index → index in the normalized answers
     * @param list<Answer> $storedAnswers the answers just saved, in stored order
     * @param list<string> $warnings
     */
    private function storeTranslations(array $rawItem, bool $noOptionFeedback, array $positions, array $storedAnswers, Question $question, int $num, array &$warnings): void {
        if (!is_array($rawItem['translations'] ?? null) && !self::anyAnswerTranslation($rawItem)) {
            return;
        }
        // Only answers that were stored: cut to MAX_ANSWERS, or the model answer of an open question.
        $positions = array_filter($positions, static fn (int $index): bool => $index < count($storedAnswers));
        $isCorrect = array_map(static fn (Answer $a): bool => (bool)$a->getIsCorrect(), $storedAnswers);
        $checked = $this->poolImport->translationsFrom($rawItem, $noOptionFeedback, $positions, $isCorrect, (string)$num, $this->l10n, $warnings);
        $this->poolImport->storeTranslations([
            'id' => $question->getId(),
            'answers' => array_map(static fn (Answer $a): array => ['id' => $a->getId()], $storedAnswers),
        ], $checked, (string)$num, $this->l10n, $warnings);
    }

    /** @param array<mixed> $rawItem */
    private static function anyAnswerTranslation(array $rawItem): bool {
        foreach (is_array($rawItem['answers'] ?? null) ? $rawItem['answers'] : [] as $answer) {
            if (is_array($answer) && is_array($answer['translations'] ?? null)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The pool fields of a learning-pool/2 document (or of its one pool object) that hold a
     * value — what this dialog does not apply, since it imports into an existing pool.
     *
     * @param array<mixed> $pool
     * @return list<string>
     */
    private static function poolFieldsIn(array $pool): array {
        $fields = [];
        foreach (['name', 'pool_name', 'description', 'handbook_key', 'handbook_title', 'chapter_key', 'chapter_title', 'chapter_order'] as $key) {
            if (self::scalarText($pool[$key] ?? null) !== '') {
                $fields[] = $key;
            }
        }
        return $fields;
    }

    /**
     * File upload endpoint — accepts multipart/form-data with a CSV or JSON file.
     * Auto-detects format from file extension and content.
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 5, period: 60)]
    public function importFile(int $poolId): DataResponse {
        if (!$this->canEditPool($poolId)) {
            return new DataResponse(['error' => $this->l10n->t('No edit access to this pool')], Http::STATUS_FORBIDDEN);
        }

        $file = $this->request->getUploadedFile('file');
        if ($file === null || $file['error'] !== UPLOAD_ERR_OK) {
            return new DataResponse(['error' => $this->l10n->t('No file uploaded or upload error')], Http::STATUS_BAD_REQUEST);
        }

        $maxBytes = $this->getMaxImportBytes();
        if ($file['size'] > $maxBytes) {
            return new DataResponse(['error' => $this->l10n->t('File too large (max %s MB)', [(int)($maxBytes / 1024 / 1024)])], Http::STATUS_BAD_REQUEST);
        }

        $content = file_get_contents($file['tmp_name']);
        if ($content === false || $content === '') {
            return new DataResponse(['error' => $this->l10n->t('Could not read uploaded file')], Http::STATUS_BAD_REQUEST);
        }

        $content = $this->normalizeText($content);

        // Format as in the import dialog: the extension .json/.csv decides first. Without one of
        // them, JSON only if the content really decodes to a list or object — a CSV whose first
        // field starts with "[" or "{" ("[Network] Which port…") stays CSV.
        $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
        if ($ext === 'json') {
            $isJson = true;
        } elseif ($ext === 'csv') {
            $isJson = false;
        } else {
            $isJson = is_array(json_decode($content, true));
        }

        if ($isJson) {
            return $this->importJson($poolId, $content);
        } else {
            return $this->importCsv($poolId, $content);
        }
    }
}
