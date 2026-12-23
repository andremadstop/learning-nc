<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\DuelSession;
use OCA\Learning\Db\DuelSessionMapper;
use OCA\Learning\Db\LeagueChallenge;
use OCA\Learning\Db\LeagueChallengeMapper;
use OCA\Learning\Db\LeagueResult;
use OCA\Learning\Db\LeagueResultMapper;
use OCA\Learning\Db\LeagueSeason;
use OCA\Learning\Db\LeagueSeasonMapper;
use OCA\Learning\Db\UserTelosMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;

class LeagueService {
    private const SEASON_DURATION_DAYS = 14;
    private const CHALLENGE_TIMEOUT_DAYS = 5;
    private const MIN_PARTICIPANTS = 4;
    private const LEAGUE_NUM_QUESTIONS = 10;
    private const CL_NUM_QUESTIONS = 15;

    public function __construct(
        private LeagueSeasonMapper $seasonMapper,
        private LeagueChallengeMapper $challengeMapper,
        private LeagueResultMapper $resultMapper,
        private CourseService $courseService,
        private CourseMapper $courseMapper,
        private CourseMemberMapper $courseMemberMapper,
        private DuelSessionMapper $duelSessionMapper,
        private IDBConnection $db,
        private IUserManager $userManager,
        // GitHub #70: the admin's gamification switch. Optional so older callers keep working;
        // without it the league counts as on, as before.
        private ?XpService $xpService = null,
        // The class register visibility behind the name rule. Without it every profile counts as private.
        private ?UserTelosMapper $userTelosMapper = null
    ) {
    }

    /**
     * GitHub #70: with gamification off the competition area is gone for every role, and the
     * league reads hand out no standings either (as getLeaderboard() does). The access check runs
     * first, so a non-member still gets its error.
     */
    private function gamificationOff(): bool {
        return $this->xpService !== null && !$this->xpService->isGamificationEnabled();
    }

    /**
     * GitHub #70: the league writes (create, start and finish a season, challenge, accept) are
     * closed too while gamification is off, so a direct API call sets up no season and no duel.
     * Called after the access check, so a non-member still gets its error.
     */
    private function assertGamificationOn(): void {
        if ($this->gamificationOff()) {
            throw new \RuntimeException('League is not available');
        }
    }

    /**
     * The course switch mode_config.league, closed for every role like the tab (utils/courseView.js).
     * findById() returns the config decoded; a missing key counts as on.
     */
    private function assertLeagueOn(array $courseContext): void {
        if (!self::modeOn($courseContext, 'league')) {
            throw new CourseModeClosedException('league');
        }
    }

    private static function modeOn(array $courseContext, string $modeKey): bool {
        $modeConfig = is_array($courseContext['mode_config'] ?? null) ? $courseContext['mode_config'] : [];
        return ($modeConfig[$modeKey] ?? true) !== false;
    }

    public function getOverview(int $courseId, string $userId): array {
        $courseContext = $this->courseService->findById($courseId, $userId);
        $this->assertLeagueOn($courseContext);
        $gamificationOff = $this->gamificationOff();
        $season = $gamificationOff ? null : $this->getLatestSeason($courseId);

        $overview = [
            'season' => null,
            'standings' => [],
            'incoming_challenges' => [],
            'outgoing_challenges' => [],
            'cl' => null,
            'can_manage' => !$gamificationOff && (bool)($courseContext['is_instructor'] ?? false),
            'can_create_season' => !$gamificationOff && (bool)($courseContext['is_instructor'] ?? false),
            'config' => [
                'season_days' => self::SEASON_DURATION_DAYS,
                'challenge_days' => self::CHALLENGE_TIMEOUT_DAYS,
                'league_questions' => self::LEAGUE_NUM_QUESTIONS,
                'cl_questions' => self::CL_NUM_QUESTIONS,
                'min_participants' => self::MIN_PARTICIPANTS,
            ],
        ];

        if ($season === null) {
            return $overview;
        }

        $this->applyForfeits($season);
        $season = $this->seasonMapper->findById($season->getId());

        $overview['season'] = $this->buildSeasonData($season);
        if ($overview['can_manage']) {
            // Below min_participants the season cannot start; the page says so beside the button.
            $overview['participant_count'] = $this->countWhoCanPlay($courseId);
        }
        $names = $this->namesForViewer($season, $courseContext, $userId);
        $overview['standings'] = $this->presentRows($this->buildStandings($season, $userId), $names, $userId);
        $overview['incoming_challenges'] = $this->buildChallengeCards($season, $userId, true, $names);
        $overview['outgoing_challenges'] = $this->buildChallengeCards($season, $userId, false, $names);
        $overview['cl'] = $this->buildChampionsLeague($season, $userId, $names);
        $overview['can_create_season'] = $overview['can_manage'] && !$this->hasOpenSeasonWork($courseId);

        return $overview;
    }

    public function createSeason(int $courseId, string $userId, int $poolId, int $clPoolId, ?string $name = null): array {
        $courseContext = $this->courseService->findById($courseId, $userId);
        $this->assertGamificationOn();
        $this->assertLeagueOn($courseContext);
        $this->assertInstructor($courseContext);

        if ($this->hasOpenSeasonWork($courseId)) {
            throw new \RuntimeException('Finish the current league season before creating a new one');
        }

        $this->assertCoursePool($courseContext, $poolId);
        $this->assertCoursePool($courseContext, $clPoolId);

        $seasonName = trim((string)$name);
        if ($seasonName === '') {
            $seasonName = 'Saison ' . (count($this->seasonMapper->findByCourse($courseId)) + 1);
        }

        $leaguePool = $this->resolvePoolContext($courseContext, $poolId);
        $clPool = $this->resolvePoolContext($courseContext, $clPoolId);

        $season = new LeagueSeason();
        $season->setCourseId($courseId);
        $season->setName($seasonName);
        $season->setPoolId($poolId);
        $season->setClPoolId($clPoolId);
        $season->setNumQuestions(self::LEAGUE_NUM_QUESTIONS);
        $season->setClNumQuestions(self::CL_NUM_QUESTIONS);
        $season->setStatus('open');
        $season->setStartedAt(null);
        $season->setEndsAt(null);
        $season->setCreatedAt(time());
        $season->setCreatedBy($userId);
        $season->setHandbookKey($leaguePool['handbook_key']);
        $season->setHandbookTitle($leaguePool['handbook_title']);
        $season->setChapterKey($leaguePool['chapter_key']);
        $season->setChapterTitle($leaguePool['chapter_title']);
        $season->setChapterOrder($leaguePool['chapter_order']);
        $season->setClHandbookKey($clPool['handbook_key']);
        $season->setClHandbookTitle($clPool['handbook_title']);
        $season->setClChapterKey($clPool['chapter_key']);
        $season->setClChapterTitle($clPool['chapter_title']);
        $season->setClChapterOrder($clPool['chapter_order']);

        $this->seasonMapper->insert($season);

        return $this->getOverview($courseId, $userId);
    }

    public function startSeason(int $courseId, int $seasonId, string $userId): array {
        $courseContext = $this->courseService->findById($courseId, $userId);
        $this->assertGamificationOn();
        $this->assertLeagueOn($courseContext);
        $this->assertInstructor($courseContext);

        $season = $this->getSeasonForCourse($courseId, $seasonId);
        if ($season->getStatus() !== 'open') {
            throw new \RuntimeException('Season is not open');
        }

        $participantCount = $this->countWhoCanPlay($courseId);
        if ($participantCount < self::MIN_PARTICIPANTS) {
            throw new \RuntimeException('At least 4 participants are required to start a season');
        }

        $now = time();
        $season->setStatus('active');
        $season->setStartedAt($now);
        $season->setEndsAt($now + (self::SEASON_DURATION_DAYS * 86400));
        $this->seasonMapper->update($season);

        return $this->getOverview($courseId, $userId);
    }

    public function finishSeason(int $courseId, int $seasonId, string $userId): array {
        $courseContext = $this->courseService->findById($courseId, $userId);
        $this->assertGamificationOn();
        $this->assertLeagueOn($courseContext);
        $this->assertInstructor($courseContext);

        $season = $this->getSeasonForCourse($courseId, $seasonId);
        if ($season->getStatus() !== 'active') {
            throw new \RuntimeException('Season is not active');
        }

        $this->applyForfeits($season);
        foreach ($this->challengeMapper->findBySeason($season->getId()) as $challenge) {
            if ($challenge->getStage() !== 'league') {
                continue;
            }
            if (!in_array($challenge->getStatus(), ['open', 'accepted'], true)) {
                continue;
            }
            $this->recordResult(
                $season,
                $challenge,
                $challenge->getDuelSessionId(),
                0,
                0,
                time(),
                true
            );
        }

        $season->setStatus('finished');
        $this->seasonMapper->update($season);
        $this->createChampionsLeague($season);

        return $this->getOverview($courseId, $userId);
    }

    /**
     * @param string $opponentRef the participant_ref of a standings row. A login id is not accepted:
     *                            it would tell a learner who is behind the initials.
     */
    public function challengeOpponent(int $courseId, int $seasonId, string $opponentRef, string $userId): array {
        $courseContext = $this->courseService->findById($courseId, $userId);
        $this->assertGamificationOn();
        $this->assertLeagueOn($courseContext);
        $season = $this->getSeasonForCourse($courseId, $seasonId);
        $this->applyForfeits($season);

        if ($season->getStatus() !== 'active') {
            throw new \RuntimeException('Season is not active');
        }
        if ($season->getEndsAt() !== null && time() > $season->getEndsAt()) {
            throw new \RuntimeException('Season has reached its end date');
        }

        $participants = $this->getCourseParticipants($courseId);
        $opponentUid = null;
        foreach ($participants as $participant) {
            if ($participant['participant_ref'] === $opponentRef) {
                $opponentUid = $participant['user_id'];
                break;
            }
        }
        if (!isset($participants[$userId]) || $opponentUid === null) {
            throw new \RuntimeException('Challenge must stay within the course');
        }
        if ($opponentUid === $userId) {
            throw new \RuntimeException('You cannot challenge yourself');
        }

        $this->assertPairingAvailable($season, $userId, $opponentUid, 'league');

        $challenge = new LeagueChallenge();
        $challenge->setSeasonId($season->getId());
        $challenge->setStage('league');
        $challenge->setRoundNumber(null);
        $challenge->setChallengerUid($userId);
        $challenge->setOpponentUid($opponentUid);
        $challenge->setDuelSessionId(null);
        $challenge->setStatus('open');
        $challenge->setCreatedAt(time());
        $challenge->setAcceptedAt(null);
        $challenge->setDeadlineAt(time() + (self::CHALLENGE_TIMEOUT_DAYS * 86400));
        $challenge->setWinnerUid(null);
        $challenge->setPlayedAt(null);
        $this->challengeMapper->insert($challenge);

        return $this->getOverview($courseId, $userId);
    }

    public function acceptChallenge(int $courseId, int $seasonId, int $challengeId, string $userId): array {
        $courseContext = $this->courseService->findById($courseId, $userId);
        $this->assertGamificationOn();
        $this->assertLeagueOn($courseContext);
        $season = $this->getSeasonForCourse($courseId, $seasonId);
        $this->applyForfeits($season);

        $challenge = $this->challengeMapper->findById($challengeId);
        if ($challenge->getSeasonId() !== $season->getId()) {
            throw new \RuntimeException('Challenge does not belong to this season');
        }
        if ($challenge->getStatus() !== 'open') {
            throw new \RuntimeException('Challenge is no longer open');
        }
        if ($challenge->getOpponentUid() !== $userId) {
            throw new \RuntimeException('Only the challenged player can accept');
        }
        if ($challenge->getStage() === 'league' && $season->getStatus() !== 'active') {
            throw new \RuntimeException('League season is no longer active');
        }

        $duel = $this->createLeagueDuel($season, $challenge);

        return [
            'duel_code' => $duel->getCode(),
            'challenge_id' => $challenge->getId(),
            'season_id' => $season->getId(),
        ];
    }

    public function getTable(int $courseId, int $seasonId, string $userId): array {
        $courseContext = $this->courseService->findById($courseId, $userId);
        $this->assertLeagueOn($courseContext);
        if ($this->gamificationOff()) {
            return [];
        }
        $season = $this->getSeasonForCourse($courseId, $seasonId);
        $this->applyForfeits($season);
        return $this->presentRows(
            $this->buildStandings($season, $userId),
            $this->namesForViewer($season, $courseContext, $userId),
            $userId
        );
    }

    public function getChampionsLeague(int $courseId, int $seasonId, string $userId): array {
        $courseContext = $this->courseService->findById($courseId, $userId);
        $this->assertLeagueOn($courseContext);
        if ($this->gamificationOff()) {
            return ['status' => 'not_available'];
        }
        $season = $this->getSeasonForCourse($courseId, $seasonId);
        $this->applyForfeits($season);
        return $this->buildChampionsLeague($season, $userId, $this->namesForViewer($season, $courseContext, $userId));
    }

    public function recordFinishedDuel(DuelSession $session): void {
        if ($session->getLeagueChallengeId() === null) {
            return;
        }

        $challenge = $this->challengeMapper->findById((int)$session->getLeagueChallengeId());
        if (in_array($challenge->getStatus(), ['finished', 'forfeit'], true)) {
            return;
        }

        $season = $this->seasonMapper->findById((int)$session->getLeagueSeasonId());
        $this->recordResult(
            $season,
            $challenge,
            (int)$session->getId(),
            (int)$session->getCreatorScore(),
            (int)$session->getOpponentScore(),
            time(),
            false
        );
    }

    /**
     * A league duel ended because one player stopped polling. $winnerUid is the player who
     * stayed; without it the challenger-wins fallback for unplayed challenges would apply.
     */
    public function recordExpiredDuel(DuelSession $session, ?string $winnerUid = null): void {
        if ($session->getLeagueChallengeId() === null) {
            return;
        }

        $challenge = $this->challengeMapper->findById((int)$session->getLeagueChallengeId());
        if (in_array($challenge->getStatus(), ['finished', 'forfeit'], true)) {
            return;
        }

        $season = $this->seasonMapper->findById((int)$session->getLeagueSeasonId());
        $this->recordResult($season, $challenge, (int)$session->getId(), 0, 0, time(), true, $winnerUid);
    }

    private function getLatestSeason(int $courseId): ?LeagueSeason {
        $seasons = $this->seasonMapper->findByCourse($courseId);
        return $seasons[0] ?? null;
    }

    private function hasOpenSeasonWork(int $courseId): bool {
        $season = $this->getLatestSeason($courseId);
        if ($season === null) {
            return false;
        }

        if (in_array($season->getStatus(), ['open', 'active'], true)) {
            return true;
        }

        foreach ($this->challengeMapper->findBySeason($season->getId()) as $challenge) {
            if (in_array($challenge->getStatus(), ['open', 'accepted'], true)) {
                return true;
            }
        }

        return false;
    }

    private function getSeasonForCourse(int $courseId, int $seasonId): LeagueSeason {
        $season = $this->seasonMapper->findById($seasonId);
        if ($season->getCourseId() !== $courseId) {
            throw new \RuntimeException('Season does not belong to this course');
        }
        return $season;
    }

    private function assertInstructor(array $courseContext): void {
        if (empty($courseContext['is_instructor'])) {
            throw new \RuntimeException('Only instructors can manage league seasons');
        }
    }

    private function assertCoursePool(array $courseContext, int $poolId): void {
        foreach ($courseContext['pools'] ?? [] as $pool) {
            if ((int)($pool['pool_id'] ?? 0) === $poolId) {
                return;
            }
        }

        throw new \RuntimeException('Selected pool is not assigned to this course');
    }

    private function buildSeasonData(LeagueSeason $season): array {
        $data = $season->jsonSerialize();
        // The login id of the instructor who created the season.
        unset($data['created_by']);
        $poolContext = $this->getPoolContext((int)$season->getPoolId());
        $clPoolContext = $this->getPoolContext((int)$season->getClPoolId());
        $data['pool_name'] = $poolContext['name'];
        $data['cl_pool_name'] = $clPoolContext['name'];
        $data['handbook_key'] = $data['handbook_key'] ?? $poolContext['handbook_key'];
        $data['handbook_title'] = $data['handbook_title'] ?? $poolContext['handbook_title'];
        $data['chapter_key'] = $data['chapter_key'] ?? $poolContext['chapter_key'];
        $data['chapter_title'] = $data['chapter_title'] ?? $poolContext['chapter_title'];
        $data['chapter_order'] = $data['chapter_order'] ?? $poolContext['chapter_order'];
        $data['cl_handbook_key'] = $data['cl_handbook_key'] ?? $clPoolContext['handbook_key'];
        $data['cl_handbook_title'] = $data['cl_handbook_title'] ?? $clPoolContext['handbook_title'];
        $data['cl_chapter_key'] = $data['cl_chapter_key'] ?? $clPoolContext['chapter_key'];
        $data['cl_chapter_title'] = $data['cl_chapter_title'] ?? $clPoolContext['chapter_title'];
        $data['cl_chapter_order'] = $data['cl_chapter_order'] ?? $clPoolContext['chapter_order'];
        return $data;
    }

    private function getPoolContext(int $poolId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select(
            'name',
            'handbook_key',
            'handbook_title',
            'chapter_key',
            'chapter_title',
            'chapter_order'
        )
            ->from('learning_pools')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        if ($row === false) {
            return [
                'name' => '(deleted)',
                'handbook_key' => null,
                'handbook_title' => null,
                'chapter_key' => null,
                'chapter_title' => null,
                'chapter_order' => null,
            ];
        }
        return [
            'name' => $row['name'] ?: '(deleted)',
            'handbook_key' => $row['handbook_key'] ?? null,
            'handbook_title' => $row['handbook_title'] ?? null,
            'chapter_key' => $row['chapter_key'] ?? null,
            'chapter_title' => $row['chapter_title'] ?? null,
            'chapter_order' => isset($row['chapter_order']) ? (int)$row['chapter_order'] : null,
        ];
    }

    private function resolvePoolContext(array $courseContext, int $poolId): array {
        foreach ($courseContext['pools'] ?? [] as $pool) {
            if ((int)($pool['pool_id'] ?? 0) !== $poolId) {
                continue;
            }

            return [
                'handbook_key' => $pool['handbook_key'] ?? null,
                'handbook_title' => $pool['handbook_title'] ?? null,
                'chapter_key' => $pool['chapter_key'] ?? null,
                'chapter_title' => $pool['chapter_title'] ?? null,
                'chapter_order' => isset($pool['chapter_order']) ? (int)$pool['chapter_order'] : null,
            ];
        }

        return [
            'handbook_key' => null,
            'handbook_title' => null,
            'chapter_key' => null,
            'chapter_title' => null,
            'chapter_order' => null,
        ];
    }

    /**
     * The learners of the course, the same circle as the leaderboard (CourseService::getLeaderboard):
     * members with the role student, without the demo accounts. Whoever teaches the course does not play.
     *
     * @return array<array-key, array{user_id: string, participant_ref: string, display_name: string}>
     */
    private function getCourseParticipants(int $courseId): array {
        $ownerId = $this->courseMapper->findById($courseId)->getInstructorId();
        $participants = [];
        foreach ($this->courseMemberMapper->findByCourse($courseId) as $member) {
            $userId = (string)$member->getUserId();
            if ($member->getRole() !== 'student' || $userId === $ownerId || str_starts_with($userId, 'demo-')) {
                continue;
            }
            $participants[$userId] = [
                'user_id' => $userId,
                // The membership row: resolvable here, says nothing about the account.
                'participant_ref' => (string)$member->getId(),
                'display_name' => $this->displayName($userId),
            ];
        }

        return $participants;
    }

    /** Learners who could play a new season: a disabled account cannot. */
    private function countWhoCanPlay(int $courseId): int {
        return count(array_diff_key($this->getCourseParticipants($courseId), DisabledAccounts::all($this->userManager)));
    }

    private function displayName(string $userId): string {
        $user = $this->userManager->get($userId);
        return $user ? $user->getDisplayName() : $userId;
    }

    /**
     * The name of every player of the season as the viewer may see it, by the rule of the
     * leaderboard. Old matches can name people who teach the course or have left it: they are
     * covered too, and without a membership nobody's class register profile counts as visible.
     *
     * @return array<array-key, string> user id => name
     */
    private function namesForViewer(LeagueSeason $season, array $courseContext, string $viewerUid): array {
        $courseId = (int)$season->getCourseId();
        $userIds = [];
        foreach ($this->getCourseParticipants($courseId) as $participant) {
            $userIds[] = $participant['user_id'];
        }
        foreach ($this->challengeMapper->findBySeason($season->getId()) as $challenge) {
            array_push($userIds, (string)$challenge->getChallengerUid(), (string)$challenge->getOpponentUid());
        }
        $userIds = array_values(array_unique($userIds));

        $memberIds = array_map(
            static fn (CourseMember $member): string => (string)$member->getUserId(),
            $this->courseMemberMapper->findByCourse($courseId)
        );
        return $this->resolveNames(
            $userIds,
            array_values(array_intersect($userIds, $memberIds)),
            $viewerUid,
            (bool)($courseContext['is_instructor'] ?? false),
            self::modeOn($courseContext, 'classbook')
        );
    }

    /**
     * The names of the players of a duel as the viewer may see them, by the same rule: a duel of
     * the league or of a course must not undo what the standings mask. A league duel names its
     * season, not its course. Without a course (a duel by code alone) others are initials.
     *
     * @param string[] $userIds
     * @return array<array-key, string> user id => name
     */
    public function playerNames(?int $courseId, ?int $seasonId, array $userIds, string $viewerUid): array {
        $isInstructor = false;
        $classbookOn = false;
        $enrolled = [];
        try {
            if ($courseId === null && $seasonId !== null) {
                $courseId = (int)$this->seasonMapper->findById($seasonId)->getCourseId();
            }
            if ($courseId !== null) {
                $course = $this->courseMapper->findById($courseId);
                $isInstructor = $course->getInstructorId() === $viewerUid
                    || $this->memberRole($courseId, $viewerUid) === 'instructor';
                $classbookOn = CourseService::isModeEnabledInConfig($course->getModeConfig(), 'classbook');
                foreach ($isInstructor || !$classbookOn ? [] : $userIds as $userId) {
                    if ($this->memberRole($courseId, $userId) !== null) {
                        $enrolled[] = $userId;
                    }
                }
            }
        } catch (DoesNotExistException $e) {
            // The course or season is gone: initials.
        }
        return $this->resolveNames($userIds, $enrolled, $viewerUid, $isInstructor, $classbookOn);
    }

    private function memberRole(int $courseId, string $userId): ?string {
        try {
            return (string)$this->courseMemberMapper->findByCourseAndUser($courseId, $userId)->getRole();
        } catch (DoesNotExistException $e) {
            return null;
        }
    }

    /**
     * @param string[] $userIds
     * @param string[] $enrolled those of them whose class register profile may count
     * @return array<array-key, string> user id => name
     */
    private function resolveNames(array $userIds, array $enrolled, string $viewerUid, bool $isInstructor, bool $classbookOn): array {
        $visibility = [];
        if (!$isInstructor && $classbookOn && $enrolled !== [] && $this->userTelosMapper !== null) {
            foreach ($this->userTelosMapper->findByUserIds($enrolled) as $telos) {
                $visibility[$telos->getUserId()] = $telos->getVisibility();
            }
        }

        $names = [];
        foreach ($userIds as $userId) {
            $names[$userId] = CourseService::competitionName(
                $userId,
                $this->displayName($userId),
                $viewerUid,
                $isInstructor,
                $classbookOn,
                $visibility[$userId] ?? null
            );
        }
        return $names;
    }

    /**
     * Standings rows as they leave the server: the name the viewer may see, no login id.
     *
     * @param array<array-key, string> $names from namesForViewer()
     */
    private function presentRows(array $rows, array $names, string $viewerUid): array {
        return array_map(static function (array $row) use ($names, $viewerUid): array {
            $row['is_me'] = $row['user_id'] === $viewerUid;
            $row['display_name'] = $names[$row['user_id']] ?? '?';
            unset($row['user_id']);
            return $row;
        }, $rows);
    }

    /** Internal rows with user_id and the full name; presentRows() makes them fit to hand out. */
    private function buildStandings(LeagueSeason $season, string $viewerUid): array {
        $participants = $this->getCourseParticipants((int)$season->getCourseId());
        $rows = [];
        foreach ($participants as $participant) {
            // Not the array key: PHP turns a numeric login id into an int there.
            $userId = $participant['user_id'];
            $rows[$userId] = [
                'user_id' => $userId,
                'participant_ref' => $participant['participant_ref'],
                'display_name' => $participant['display_name'],
                'played' => 0,
                'wins' => 0,
                'draws' => 0,
                'losses' => 0,
                'points' => 0,
                'point_difference' => 0,
                'goals_for' => 0,
                'goals_against' => 0,
                'pairing_state' => $userId === $viewerUid ? 'self' : 'available',
                'pairing_challenge_id' => null,
                'duel_code' => null,
                'can_challenge' => false,
            ];
        }

        foreach ($this->getSeasonResults($season, 'league') as $result) {
            $aUid = $result->getPlayerAUid();
            $bUid = $result->getPlayerBUid();
            if (!isset($rows[$aUid]) || !isset($rows[$bUid])) {
                continue;
            }

            $rows[$aUid]['played']++;
            $rows[$bUid]['played']++;
            $rows[$aUid]['points'] += (int)$result->getLeaguePointsA();
            $rows[$bUid]['points'] += (int)$result->getLeaguePointsB();
            $rows[$aUid]['goals_for'] += (int)$result->getScoreA();
            $rows[$aUid]['goals_against'] += (int)$result->getScoreB();
            $rows[$bUid]['goals_for'] += (int)$result->getScoreB();
            $rows[$bUid]['goals_against'] += (int)$result->getScoreA();
            $rows[$aUid]['point_difference'] += (int)$result->getScoreA() - (int)$result->getScoreB();
            $rows[$bUid]['point_difference'] += (int)$result->getScoreB() - (int)$result->getScoreA();

            if ((int)$result->getLeaguePointsA() === 3) {
                $rows[$aUid]['wins']++;
                $rows[$bUid]['losses']++;
            } elseif ((int)$result->getLeaguePointsB() === 3) {
                $rows[$bUid]['wins']++;
                $rows[$aUid]['losses']++;
            } else {
                $rows[$aUid]['draws']++;
                $rows[$bUid]['draws']++;
            }
        }

        $pairings = $this->buildViewerPairings($season, $viewerUid);
        $viewerPlays = isset($rows[$viewerUid]);
        foreach ($rows as &$row) {
            $userId = $row['user_id'];
            if ($userId === $viewerUid) {
                $row['pairing_state'] = 'self';
                continue;
            }

            $pairing = $pairings[$userId] ?? null;
            if ($pairing !== null) {
                $row['pairing_state'] = $pairing['state'];
                $row['pairing_challenge_id'] = $pairing['challenge_id'];
                $row['duel_code'] = $pairing['duel_code'];
            } elseif (!$viewerPlays || $season->getStatus() !== 'active') {
                $row['pairing_state'] = 'locked';
            }

            $row['can_challenge'] = $row['pairing_state'] === 'available' && $season->getStatus() === 'active';
        }
        unset($row);

        $rows = array_values($rows);
        usort($rows, static function (array $left, array $right): int {
            if ($left['points'] !== $right['points']) {
                return $right['points'] <=> $left['points'];
            }
            if ($left['point_difference'] !== $right['point_difference']) {
                return $right['point_difference'] <=> $left['point_difference'];
            }
            if ($left['wins'] !== $right['wins']) {
                return $right['wins'] <=> $left['wins'];
            }
            return strcasecmp((string)$left['display_name'], (string)$right['display_name']);
        });

        foreach ($rows as $index => &$row) {
            $row['rank'] = $index + 1;
        }
        unset($row);

        return $rows;
    }

    private function buildViewerPairings(LeagueSeason $season, string $viewerUid): array {
        $pairings = [];

        foreach ($this->getSeasonResults($season, 'league') as $result) {
            $otherUid = null;
            if ($result->getPlayerAUid() === $viewerUid) {
                $otherUid = $result->getPlayerBUid();
            } elseif ($result->getPlayerBUid() === $viewerUid) {
                $otherUid = $result->getPlayerAUid();
            }

            if ($otherUid !== null) {
                $pairings[$otherUid] = [
                    'state' => 'played',
                    'challenge_id' => $result->getChallengeId(),
                    'duel_code' => null,
                ];
            }
        }

        foreach ($this->challengeMapper->findBySeason($season->getId()) as $challenge) {
            if ($challenge->getStage() !== 'league') {
                continue;
            }
            if (!in_array($challenge->getStatus(), ['open', 'accepted'], true)) {
                continue;
            }

            $otherUid = null;
            $state = null;
            if ($challenge->getChallengerUid() === $viewerUid) {
                $otherUid = $challenge->getOpponentUid();
                $state = $challenge->getStatus() === 'accepted' ? 'accepted' : 'open_outgoing';
            } elseif ($challenge->getOpponentUid() === $viewerUid) {
                $otherUid = $challenge->getChallengerUid();
                $state = $challenge->getStatus() === 'accepted' ? 'accepted' : 'open_incoming';
            }

            if ($otherUid !== null && !isset($pairings[$otherUid])) {
                $pairings[$otherUid] = [
                    'state' => $state,
                    'challenge_id' => $challenge->getId(),
                    'duel_code' => $this->getDuelCode($challenge->getDuelSessionId()),
                ];
            }
        }

        return $pairings;
    }

    private function buildChallengeCards(LeagueSeason $season, string $viewerUid, bool $incoming, array $names): array {
        $cards = [];
        foreach ($this->challengeMapper->findBySeason($season->getId()) as $challenge) {
            if (!in_array($challenge->getStatus(), ['open', 'accepted'], true)) {
                continue;
            }

            $isIncoming = $challenge->getOpponentUid() === $viewerUid;
            $isOutgoing = $challenge->getChallengerUid() === $viewerUid;
            if (($incoming && !$isIncoming) || (!$incoming && !$isOutgoing)) {
                continue;
            }

            $cards[] = [
                'id' => $challenge->getId(),
                'stage' => $challenge->getStage(),
                'round_number' => $challenge->getRoundNumber(),
                'status' => $challenge->getStatus(),
                'challenger_name' => $names[$challenge->getChallengerUid()] ?? '?',
                'opponent_name' => $names[$challenge->getOpponentUid()] ?? '?',
                'deadline_at' => $challenge->getDeadlineAt(),
                'duel_code' => $this->getDuelCode($challenge->getDuelSessionId()),
                'can_accept' => $isIncoming && $challenge->getStatus() === 'open',
                'can_open_duel' => $challenge->getStatus() === 'accepted' && $challenge->getDuelSessionId() !== null,
                'title' => $challenge->getStage() === 'cl'
                    ? 'Champions League ' . ($challenge->getRoundNumber() === 2 ? 'Finale' : 'Halbfinale')
                    : 'Liga-Duell',
            ];
        }

        usort($cards, static function (array $left, array $right): int {
            return [$left['status'], $left['deadline_at']] <=> [$right['status'], $right['deadline_at']];
        });

        return $cards;
    }

    private function buildChampionsLeague(LeagueSeason $season, string $viewerUid, array $names): array {
        $clChallenges = array_values(array_filter(
            $this->challengeMapper->findBySeason($season->getId()),
            static fn (LeagueChallenge $challenge): bool => $challenge->getStage() === 'cl'
        ));

        if (count($clChallenges) === 0) {
            $qualifiedPlayers = $this->presentRows($this->getQualifiedPlayers($season), $names, $viewerUid);
            if (count($qualifiedPlayers) < 4) {
                return [
                    'status' => 'unavailable',
                    'message' => 'Weniger als 4 aktive Spieler haben Liga-Duelle gespielt.',
                    'rounds' => [],
                    'qualified_players' => $qualifiedPlayers,
                ];
            }

            return [
                'status' => $season->getStatus() === 'finished' ? 'pending' : 'locked',
                'rounds' => [],
                'qualified_players' => $qualifiedPlayers,
            ];
        }

        $rounds = [];
        foreach ([1 => 'Halbfinale', 2 => 'Finale'] as $roundNumber => $title) {
            $roundMatches = [];
            foreach ($clChallenges as $challenge) {
                if ((int)$challenge->getRoundNumber() !== $roundNumber) {
                    continue;
                }
                $winnerUid = $challenge->getWinnerUid();
                $roundMatches[] = [
                    'id' => $challenge->getId(),
                    'title' => $title,
                    'status' => $challenge->getStatus(),
                    'challenger_name' => $names[$challenge->getChallengerUid()] ?? '?',
                    'opponent_name' => $names[$challenge->getOpponentUid()] ?? '?',
                    'winner_name' => $winnerUid !== null ? ($names[$winnerUid] ?? '?') : null,
                    'duel_code' => $this->getDuelCode($challenge->getDuelSessionId()),
                    'can_accept' => $challenge->getOpponentUid() === $viewerUid && $challenge->getStatus() === 'open',
                    'can_open_duel' => $challenge->getStatus() === 'accepted' && $challenge->getDuelSessionId() !== null,
                    'deadline_at' => $challenge->getDeadlineAt(),
                ];
            }
            $rounds[] = [
                'round_number' => $roundNumber,
                'title' => $title,
                'matches' => $roundMatches,
            ];
        }

        $finalChallenge = null;
        foreach ($clChallenges as $challenge) {
            if ((int)$challenge->getRoundNumber() === 2) {
                $finalChallenge = $challenge;
                break;
            }
        }

        $championUid = $finalChallenge ? $finalChallenge->getWinnerUid() : null;

        return [
            'status' => $finalChallenge && in_array($finalChallenge->getStatus(), ['finished', 'forfeit'], true)
                ? 'finished'
                : 'active',
            'champion_name' => $championUid !== null ? ($names[$championUid] ?? '?') : null,
            'rounds' => $rounds,
            'qualified_players' => $this->presentRows($this->getQualifiedPlayers($season), $names, $viewerUid),
        ];
    }

    private function getQualifiedPlayers(LeagueSeason $season): array {
        $rows = $this->buildStandings($season, '');
        $qualified = array_values(array_filter($rows, static fn (array $row): bool => $row['played'] > 0));
        return array_slice($qualified, 0, 4);
    }

    private function createChampionsLeague(LeagueSeason $season): void {
        $existingCl = array_filter(
            $this->challengeMapper->findBySeason($season->getId()),
            static fn (LeagueChallenge $challenge): bool => $challenge->getStage() === 'cl'
        );
        if (!empty($existingCl)) {
            return;
        }

        $qualified = $this->getQualifiedPlayers($season);
        if (count($qualified) < 4) {
            return;
        }

        $pairs = [
            [$qualified[0]['user_id'], $qualified[3]['user_id']],
            [$qualified[1]['user_id'], $qualified[2]['user_id']],
        ];

        foreach ($pairs as [$challengerUid, $opponentUid]) {
            $challenge = new LeagueChallenge();
            $challenge->setSeasonId($season->getId());
            $challenge->setStage('cl');
            $challenge->setRoundNumber(1);
            $challenge->setChallengerUid($challengerUid);
            $challenge->setOpponentUid($opponentUid);
            $challenge->setDuelSessionId(null);
            $challenge->setStatus('open');
            $challenge->setCreatedAt(time());
            $challenge->setAcceptedAt(null);
            $challenge->setDeadlineAt(time() + (self::CHALLENGE_TIMEOUT_DAYS * 86400));
            $challenge->setWinnerUid(null);
            $challenge->setPlayedAt(null);
            $this->challengeMapper->insert($challenge);
        }
    }

    private function ensureFinalRound(LeagueSeason $season): void {
        $semifinals = [];
        $finalExists = false;
        foreach ($this->challengeMapper->findBySeason($season->getId()) as $challenge) {
            if ($challenge->getStage() !== 'cl') {
                continue;
            }
            if ((int)$challenge->getRoundNumber() === 1 && in_array($challenge->getStatus(), ['finished', 'forfeit'], true)) {
                $semifinals[] = $challenge;
            }
            if ((int)$challenge->getRoundNumber() === 2) {
                $finalExists = true;
            }
        }

        if ($finalExists || count($semifinals) < 2) {
            return;
        }

        $standings = $this->buildStandings($season, '');
        $rankMap = [];
        foreach ($standings as $row) {
            $rankMap[$row['user_id']] = $row['rank'];
        }

        $winners = array_map(static fn (LeagueChallenge $challenge): string => $challenge->getWinnerUid(), $semifinals);
        usort($winners, static fn (string $left, string $right): int => ($rankMap[$left] ?? 999) <=> ($rankMap[$right] ?? 999));

        $challenge = new LeagueChallenge();
        $challenge->setSeasonId($season->getId());
        $challenge->setStage('cl');
        $challenge->setRoundNumber(2);
        $challenge->setChallengerUid($winners[0]);
        $challenge->setOpponentUid($winners[1]);
        $challenge->setDuelSessionId(null);
        $challenge->setStatus('open');
        $challenge->setCreatedAt(time());
        $challenge->setAcceptedAt(null);
        $challenge->setDeadlineAt(time() + (self::CHALLENGE_TIMEOUT_DAYS * 86400));
        $challenge->setWinnerUid(null);
        $challenge->setPlayedAt(null);
        $this->challengeMapper->insert($challenge);
    }

    private function assertPairingAvailable(LeagueSeason $season, string $userA, string $userB, string $stage): void {
        $pair = [$userA, $userB];
        sort($pair);

        foreach ($this->getSeasonResults($season, $stage) as $result) {
            $resultPair = [$result->getPlayerAUid(), $result->getPlayerBUid()];
            sort($resultPair);
            if ($resultPair === $pair) {
                throw new \RuntimeException('This matchup has already been played in the current season');
            }
        }

        foreach ($this->challengeMapper->findBySeason($season->getId()) as $challenge) {
            if ($challenge->getStage() !== $stage) {
                continue;
            }
            if (!in_array($challenge->getStatus(), ['open', 'accepted'], true)) {
                continue;
            }
            $challengePair = [$challenge->getChallengerUid(), $challenge->getOpponentUid()];
            sort($challengePair);
            if ($challengePair === $pair) {
                throw new \RuntimeException('There is already an open challenge for this matchup');
            }
        }
    }

    private function createLeagueDuel(LeagueSeason $season, LeagueChallenge $challenge): DuelSession {
        $poolId = $challenge->getStage() === 'cl' ? (int)$season->getClPoolId() : (int)$season->getPoolId();
        $numQuestions = $challenge->getStage() === 'cl' ? (int)$season->getClNumQuestions() : (int)$season->getNumQuestions();
        $questionIds = $this->selectQuestions($poolId, $numQuestions);
        if (count($questionIds) === 0) {
            throw new \RuntimeException('Selected league pool has no eligible duel questions');
        }

        $duel = new DuelSession();
        $duel->setCode($this->generateCode());
        $duel->setCreatorUid($challenge->getChallengerUid());
        $duel->setOpponentUid($challenge->getOpponentUid());
        $duel->setPoolId($poolId);
        $duel->setQuestionIds(json_encode($questionIds));
        $duel->setStatus('ready');
        $duel->setCurrentQuestionIndex(0);
        $duel->setCreatorScore(0);
        $duel->setOpponentScore(0);
        $duel->setCreatorReady(false);
        $duel->setOpponentReady(false);
        $duel->setCreatorLastPoll(null);
        $duel->setOpponentLastPoll(null);
        $duel->setCreatedAt(time());
        $duel->setLeagueSeasonId($season->getId());
        $duel->setLeagueChallengeId($challenge->getId());
        $duel = $this->duelSessionMapper->insert($duel);

        $challenge->setDuelSessionId($duel->getId());
        $challenge->setAcceptedAt(time());
        $challenge->setDeadlineAt(time() + (self::CHALLENGE_TIMEOUT_DAYS * 86400));
        $challenge->setStatus('accepted');
        $this->challengeMapper->update($challenge);

        return $duel;
    }

    private function selectQuestions(int $poolId, int $numQuestions): array {
        // League duels are played through DuelService: the same draw as there, single-choice
        // questions with exactly one correct option ('true_false' is the old name of 'single',
        // NULL counts as single). Any question with answer rows let in multi-select questions,
        // which a single click can never get right, and open questions, whose model answer was
        // shown as the only answer button.
        $qb = $this->db->getQueryBuilder();
        $qb->select('q.id')
            ->from('learning_questions', 'q')
            ->innerJoin('q', 'learning_answers', 'a', $qb->expr()->andX(
                $qb->expr()->eq('a.question_id', 'q.id'),
                $qb->expr()->eq('a.is_correct', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)),
            ))
            ->where($qb->expr()->eq('q.pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->in('q.question_type', $qb->createNamedParameter(['single', 'true_false'], IQueryBuilder::PARAM_STR_ARRAY)),
                $qb->expr()->isNull('q.question_type'),
            ))
            ->groupBy('q.id')
            ->having($qb->expr()->eq($qb->func()->count('a.id'), $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $questionIds = [];
        while ($row = $result->fetch()) {
            $questionIds[] = (int)$row['id'];
        }
        $result->closeCursor();

        shuffle($questionIds);
        return array_slice($questionIds, 0, $numQuestions);
    }

    private function generateCode(): string {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = bin2hex(random_bytes(3));
            try {
                $this->duelSessionMapper->findByCode($code);
            } catch (DoesNotExistException) {
                return $code;
            }
        }

        throw new \RuntimeException('Could not generate unique duel code');
    }

    private function applyForfeits(LeagueSeason $season): void {
        foreach ($this->challengeMapper->findBySeason($season->getId()) as $challenge) {
            if (!in_array($challenge->getStatus(), ['open', 'accepted'], true)) {
                continue;
            }
            if ((int)$challenge->getDeadlineAt() > time()) {
                continue;
            }

            $this->recordResult(
                $season,
                $challenge,
                $challenge->getDuelSessionId(),
                0,
                0,
                time(),
                true
            );
        }
    }

    private function recordResult(
        LeagueSeason $season,
        LeagueChallenge $challenge,
        ?int $duelSessionId,
        int $scoreA,
        int $scoreB,
        int $playedAt,
        bool $isForfeit,
        ?string $forfeitWinnerUid = null
    ): void {
        if ($this->hasResultForChallenge($challenge->getId())) {
            return;
        }

        // A forfeit in a duel that was being played goes to the player who stayed. Only a
        // challenge that was never played (deadline, season end) falls back to the challenger.
        $opponentWonForfeit = $isForfeit && $forfeitWinnerUid !== null
            && $forfeitWinnerUid === $challenge->getOpponentUid();

        $result = new LeagueResult();
        $result->setSeasonId($season->getId());
        $result->setChallengeId($challenge->getId());
        $result->setDuelSessionId($duelSessionId);
        $result->setStage($challenge->getStage());
        $result->setRoundNumber($challenge->getRoundNumber());
        $result->setPlayerAUid($challenge->getChallengerUid());
        $result->setPlayerBUid($challenge->getOpponentUid());
        $result->setScoreA($scoreA);
        $result->setScoreB($scoreB);
        $result->setPlayedAt($playedAt);

        if ($challenge->getStage() === 'league') {
            if ($opponentWonForfeit) {
                $result->setLeaguePointsA(0);
                $result->setLeaguePointsB(3);
                $result->setWinnerUid($challenge->getOpponentUid());
            } elseif ($isForfeit || $scoreA > $scoreB) {
                $result->setLeaguePointsA(3);
                $result->setLeaguePointsB(0);
                $result->setWinnerUid($challenge->getChallengerUid());
            } elseif ($scoreB > $scoreA) {
                $result->setLeaguePointsA(0);
                $result->setLeaguePointsB(3);
                $result->setWinnerUid($challenge->getOpponentUid());
            } else {
                $result->setLeaguePointsA(1);
                $result->setLeaguePointsB(1);
                $result->setWinnerUid(null);
            }
        } else {
            $result->setLeaguePointsA(0);
            $result->setLeaguePointsB(0);
            $result->setWinnerUid(
                !$opponentWonForfeit && ($scoreA >= $scoreB || $isForfeit)
                    ? $challenge->getChallengerUid()
                    : $challenge->getOpponentUid()
            );
        }

        $this->resultMapper->insert($result);

        $challenge->setWinnerUid($result->getWinnerUid());
        $challenge->setPlayedAt($playedAt);
        $challenge->setStatus($isForfeit ? 'forfeit' : 'finished');
        $this->challengeMapper->update($challenge);

        if ($isForfeit && $duelSessionId !== null) {
            try {
                $duel = $this->duelSessionMapper->findById($duelSessionId);
                if (!in_array($duel->getStatus(), ['finished', 'expired'], true)) {
                    $duel->setStatus('expired');
                    $this->duelSessionMapper->update($duel);
                }
            } catch (\Throwable) {
            }
        }

        if ($challenge->getStage() === 'cl' && (int)$challenge->getRoundNumber() === 1) {
            $this->ensureFinalRound($season);
        }
    }

    private function hasResultForChallenge(int $challengeId): bool {
        foreach ($this->resultMapper->findBySeason($this->challengeMapper->findById($challengeId)->getSeasonId()) as $result) {
            if ((int)$result->getChallengeId() === $challengeId) {
                return true;
            }
        }
        return false;
    }

    private function getSeasonResults(LeagueSeason $season, string $stage): array {
        return array_values(array_filter(
            $this->resultMapper->findBySeason($season->getId()),
            static fn (LeagueResult $result): bool => $result->getStage() === $stage
        ));
    }

    private function getDuelCode(?int $duelSessionId): ?string {
        if ($duelSessionId === null) {
            return null;
        }

        try {
            return $this->duelSessionMapper->findById($duelSessionId)->getCode();
        } catch (\Throwable) {
            return null;
        }
    }
}
