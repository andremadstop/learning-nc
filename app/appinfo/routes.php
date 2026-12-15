<?php
return [
    'routes' => [
        ['name' => 'tutor#state', 'url' => '/api/tutor/state', 'verb' => 'GET'],
        ['name' => 'tutor#start', 'url' => '/api/tutor/sessions', 'verb' => 'POST'],
        ['name' => 'tutor#show', 'url' => '/api/tutor/sessions/{id}', 'verb' => 'GET'],
        ['name' => 'tutor#tool', 'url' => '/api/tutor/sessions/{id}/tool', 'verb' => 'POST'],
        ['name' => 'tutor#turn', 'url' => '/api/tutor/sessions/{id}/turn', 'verb' => 'POST'],
        ['name' => 'tutor#selfAssess', 'url' => '/api/tutor/sessions/{id}/self-assess', 'verb' => 'POST'],
        ['name' => 'tutor#end', 'url' => '/api/tutor/sessions/{id}/end', 'verb' => 'POST'],
        // Learner profile (S20): what the tutor knows about the learner; no TutorGuard on purpose
        ['name' => 'tutor_profile#index', 'url' => '/api/tutor/profile', 'verb' => 'GET'],
        ['name' => 'tutor_profile#setPreference', 'url' => '/api/tutor/profile/preferences', 'verb' => 'PUT'],
        ['name' => 'tutor_profile#confirm', 'url' => '/api/tutor/profile/preferences/{id}/confirm', 'verb' => 'POST'],
        ['name' => 'tutor_profile#reject', 'url' => '/api/tutor/profile/preferences/{id}/reject', 'verb' => 'POST'],
        ['name' => 'tutor_profile#destroy', 'url' => '/api/tutor/profile/preferences/{id}', 'verb' => 'DELETE'],
        ['name' => 'tutor_profile#destroyMisconception', 'url' => '/api/tutor/profile/misconceptions/{id}', 'verb' => 'DELETE'],
        ['name' => 'tutor_profile#destroyAll', 'url' => '/api/tutor/profile', 'verb' => 'DELETE'],
        // Review hints for course leads (S20)
        ['name' => 'question_hint#index', 'url' => '/api/courses/{courseId}/question-hints', 'verb' => 'GET'],

        // Pages
        ['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
        ['name' => 'page#privacy', 'url' => '/privacy', 'verb' => 'GET'],
        ['name' => 'page#impressum', 'url' => '/impressum', 'verb' => 'GET'],
        // Public certificate verify page (Phase 157) — unauthenticated, server-rendered (NOT /api/)
        ['name' => 'publicVerify#verify', 'url' => '/verify/{verificationId}', 'verb' => 'GET'],

        // Vue Router History-Mode catch-all: serves index.php for all frontend routes
        // so that direct navigation / browser refresh on /courses, /tools etc. works
        ['name' => 'page#index', 'url' => '/courses', 'verb' => 'GET', 'postfix' => 'courses'],
        ['name' => 'page#index', 'url' => '/courses/{path}', 'verb' => 'GET', 'postfix' => 'coursePath', 'requirements' => ['path' => '.+']],
        ['name' => 'page#index', 'url' => '/tools', 'verb' => 'GET', 'postfix' => 'tools'],
        ['name' => 'page#index', 'url' => '/skill-map', 'verb' => 'GET', 'postfix' => 'skillmap'],
        ['name' => 'page#index', 'url' => '/settings', 'verb' => 'GET', 'postfix' => 'settings'],
        ['name' => 'page#index', 'url' => '/dashboard', 'verb' => 'GET', 'postfix' => 'dashboard'],
        ['name' => 'page#index', 'url' => '/virtuprof', 'verb' => 'GET', 'postfix' => 'virtuprof'],
        ['name' => 'page#index', 'url' => '/pools', 'verb' => 'GET', 'postfix' => 'pools'],
        ['name' => 'page#index', 'url' => '/tutor', 'verb' => 'GET', 'postfix' => 'tutor'],

        // Pools
        ['name' => 'pool#index', 'url' => '/api/pools', 'verb' => 'GET'],
        // GitHub #69: outside /api/pools/ so pool#show's {id} never swallows it
        ['name' => 'pool#inMyCourses', 'url' => '/api/my-course-pools', 'verb' => 'GET'],
        ['name' => 'pool#show', 'url' => '/api/pools/{id}', 'verb' => 'GET'],
        ['name' => 'pool#create', 'url' => '/api/pools', 'verb' => 'POST'],
        ['name' => 'pool#update', 'url' => '/api/pools/{id}', 'verb' => 'PUT'],
        ['name' => 'pool#review', 'url' => '/api/pools/{id}/review', 'verb' => 'PUT'],
        ['name' => 'pool#destroy', 'url' => '/api/pools/{id}', 'verb' => 'DELETE'],

        // Questions
        ["name" => "question#search", "url" => "/api/questions/search", "verb" => "GET"],
        ['name' => 'question#index', 'url' => '/api/pools/{poolId}/questions', 'verb' => 'GET'],
        ['name' => 'question#show', 'url' => '/api/questions/{id}', 'verb' => 'GET'],
        // Server-side grading for the Duel/Gameshow bot modes (learners get no is_correct)
        ['name' => 'question#check', 'url' => '/api/questions/{id}/check', 'verb' => 'POST'],
        ['name' => 'question#create', 'url' => '/api/questions', 'verb' => 'POST'],
        ['name' => 'question#update', 'url' => '/api/questions/{id}', 'verb' => 'PUT'],
        ['name' => 'question#review', 'url' => '/api/questions/{id}/review', 'verb' => 'PUT'],
        ['name' => 'question#destroy', 'url' => '/api/questions/{id}', 'verb' => 'DELETE'],

        // Training
        ['name' => 'training#start', 'url' => '/api/training/start', 'verb' => 'POST'],
        ['name' => 'training#answer', 'url' => '/api/training/answer', 'verb' => 'POST'],
        ['name' => 'training#submitBatch', 'url' => '/api/training/submitBatch', 'verb' => 'POST'],
        ['name' => 'training#complete', 'url' => '/api/training/complete', 'verb' => 'POST'],
        ['name' => 'training#status', 'url' => '/api/training/session/{sessionId}', 'verb' => 'GET'],
        ['name' => 'training#abort', 'url' => '/api/training/abort', 'verb' => 'POST'],

        // Leitner
        ['name' => 'leitner#queue', 'url' => '/api/leitner/queue', 'verb' => 'GET'],
        ['name' => 'leitner#queueCount', 'url' => '/api/leitner/queue/count', 'verb' => 'GET'],
        ['name' => 'leitner#remediation', 'url' => '/api/leitner/remediation', 'verb' => 'GET'],
        ['name' => 'leitner#remediationCount', 'url' => '/api/leitner/remediation/count', 'verb' => 'GET'],
        ['name' => 'leitner#initialize', 'url' => '/api/leitner/initialize', 'verb' => 'POST'],
        ['name' => 'leitner#due', 'url' => '/api/leitner/due', 'verb' => 'GET'],
        ['name' => 'leitner#answer', 'url' => '/api/leitner/answer', 'verb' => 'POST'],
        ['name' => 'leitner#stats', 'url' => '/api/leitner/stats', 'verb' => 'GET'],
        ['name' => 'leitner#readiness', 'url' => '/api/readiness/{courseId}', 'verb' => 'GET'],
        ['name' => 'leitner#streak', 'url' => '/api/streak', 'verb' => 'GET'],
        ['name' => 'leitner#badges', 'url' => '/api/badges', 'verb' => 'GET'],
        ['name' => 'leitner#badgeProgress', 'url' => '/api/badges/progress', 'verb' => 'GET'],

        // Sharing
        ['name' => 'share#index', 'url' => '/api/pools/{poolId}/shares', 'verb' => 'GET'],
        ['name' => 'share#sharedWithMe', 'url' => '/api/shared', 'verb' => 'GET'],
        ['name' => 'share#create', 'url' => '/api/pools/{poolId}/shares', 'verb' => 'POST'],
        ['name' => 'share#update', 'url' => '/api/pools/{poolId}/shares/{sharedWith}', 'verb' => 'PUT'],
        ['name' => 'share#destroy', 'url' => '/api/pools/{poolId}/shares/{sharedWith}', 'verb' => 'DELETE'],

        // Images
        ['name' => 'image#upload', 'url' => '/api/questions/{questionId}/image', 'verb' => 'POST'],
        ['name' => 'image#serve', 'url' => '/api/questions/{questionId}/image', 'verb' => 'GET'],
        ['name' => 'image#delete', 'url' => '/api/questions/{questionId}/image', 'verb' => 'DELETE'],
        // GitHub #66: media per question (QuestionMediaController)
        ['name' => 'questionMedia#index', 'url' => '/api/questions/{questionId}/media', 'verb' => 'GET'],
        ['name' => 'questionMedia#track', 'url' => '/api/question-media/{trackId}', 'verb' => 'GET'],

        // Translations
        ['name' => 'translation#questionTranslations', 'url' => '/api/questions/{questionId}/translations', 'verb' => 'GET'],
        ['name' => 'translation#translatedQuestion', 'url' => '/api/questions/{questionId}/translated', 'verb' => 'GET'],
        ['name' => 'translation#setQuestionTranslation', 'url' => '/api/questions/{questionId}/translations/{lang}', 'verb' => 'PUT'],
        ['name' => 'translation#deleteQuestionTranslation', 'url' => '/api/questions/{questionId}/translations/{lang}', 'verb' => 'DELETE'],
        ['name' => 'translation#answerTranslations', 'url' => '/api/answers/{answerId}/translations', 'verb' => 'GET'],
        ['name' => 'translation#setAnswerTranslation', 'url' => '/api/answers/{answerId}/translations/{lang}', 'verb' => 'PUT'],
        ['name' => 'translation#deleteAnswerTranslation', 'url' => '/api/answers/{answerId}/translations/{lang}', 'verb' => 'DELETE'],

        // Import
        ['name' => 'import#importCsv', 'url' => '/api/pools/{poolId}/import/csv', 'verb' => 'POST'],
        ['name' => 'import#importJson', 'url' => '/api/pools/{poolId}/import/json', 'verb' => 'POST'],
        ['name' => 'import#importFile', 'url' => '/api/pools/{poolId}/import/file', 'verb' => 'POST'],
        // Whole pools with their questions, the format of occ learning:import-pool-json (instructors)
        ['name' => 'pool_import#importPools', 'url' => '/api/pools/import', 'verb' => 'POST'],

        // Export
        ['name' => 'export#exportCsv', 'url' => '/api/pools/{poolId}/export/csv', 'verb' => 'GET'],
        ['name' => 'export#exportJson', 'url' => '/api/pools/{poolId}/export/json', 'verb' => 'GET'],
        ['name' => 'dataExport#myData', 'url' => '/api/export/my-data', 'verb' => 'GET'],
        ['name' => 'export#getCalendarToken', 'url' => '/api/v1/user/calendar-token', 'verb' => 'GET'],
        ['name' => 'export#regenerateCalendarToken', 'url' => '/api/v1/user/calendar-token/regenerate', 'verb' => 'POST'],
        // Legacy alias of ics#feed for calendars subscribed under v2.7.0 (audit #134)
        ['name' => 'export#exportIcsPublic', 'url' => '/api/v1/calendar/{token}.ics', 'verb' => 'GET'],
        ['name' => 'ics#generate', 'url' => '/api/ics/generate', 'verb' => 'POST'],
        ['name' => 'ics#feed', 'url' => '/api/ics/{token}', 'verb' => 'GET'],

        // Telos (personal learning profile)
        ['name' => 'telos#getTelos',                'url' => '/api/profile/telos',              'verb' => 'GET'],
        ['name' => 'telos#saveTelos',               'url' => '/api/profile/telos',              'verb' => 'POST'],
        ['name' => 'telos#updateTelos',             'url' => '/api/profile/telos',              'verb' => 'PUT'],
        ['name' => 'telos#getStatus',               'url' => '/api/profile/telos/status',       'verb' => 'GET'],
        ['name' => 'telos#getConsentStatus',         'url' => '/api/profile/telos/consent',      'verb' => 'GET'],
        ['name' => 'telos#saveConsent',              'url' => '/api/profile/telos/consent',      'verb' => 'POST'],
        ['name' => 'telos#revokeConsent',            'url' => '/api/profile/telos/consent',      'verb' => 'DELETE'],
        ['name' => 'telos#getQuestions',             'url' => '/api/profile/telos/questions',    'verb' => 'GET'],
        ['name' => 'telos#processInterview',         'url' => '/api/profile/telos/interview',    'verb' => 'POST'],
        ['name' => 'telos#getCourseTelosAggregate', 'url' => '/api/courses/{courseId}/telos',   'verb' => 'GET'],
        ['name' => 'telos#getCourseBuddies',        'url' => '/api/courses/{courseId}/buddies', 'verb' => 'GET'],

        // User State (consolidated endpoint)
        ['name' => 'user_state#state', 'url' => '/api/v1/user/state', 'verb' => 'GET'],
        ['name' => 'user_state#missions', 'url' => '/api/v1/missions', 'verb' => 'GET'],
        ['name' => 'user_state#claimMission', 'url' => '/api/v1/missions/{missionKey}/claim', 'verb' => 'POST'],
        ['name' => 'user_state#updateSettings', 'url' => '/api/v1/user/settings', 'verb' => 'PUT'],
        ['name' => 'user_state#dailyChallenge', 'url' => '/api/v1/daily-challenge', 'verb' => 'GET'],
        ['name' => 'user_state#answerChallenge', 'url' => '/api/v1/daily-challenge/answer', 'verb' => 'POST'],

        // Settings
        ['name' => 'settings#getAdmin', 'url' => '/api/settings/admin', 'verb' => 'GET'],
        ['name' => 'settings#getAdminAudit', 'url' => '/api/settings/admin/audit', 'verb' => 'GET'],
        ['name' => 'settings#initCertIssuer', 'url' => '/api/settings/admin/cert-issuer', 'verb' => 'POST'],
        ['name' => 'settings#saveAdmin', 'url' => '/api/settings/admin', 'verb' => 'PUT'],
        // GitHub #60: instructor groups and people (admin-only, checked again in the controller)
        ['name' => 'instructorAccess#get', 'url' => '/api/settings/admin/instructors', 'verb' => 'GET'],
        ['name' => 'instructorAccess#save', 'url' => '/api/settings/admin/instructors', 'verb' => 'PUT'],
        ['name' => 'instructorAccess#search', 'url' => '/api/settings/admin/instructor-search', 'verb' => 'GET'],
        // 5.7.0: admin connection test — fixed test message, Gemini/Ollama only (AdminAiController)
        ['name' => 'adminAi#test', 'url' => '/api/admin/ai/test', 'verb' => 'POST'],
        // audit 2026-11: operator details for imprint/privacy (admin form; public fields for signed-in users)
        ['name' => 'legalOperator#get', 'url' => '/api/settings/admin/operator', 'verb' => 'GET'],
        ['name' => 'legalOperator#save', 'url' => '/api/settings/admin/operator', 'verb' => 'PUT'],
        ['name' => 'legalOperator#show', 'url' => '/api/legal/operator', 'verb' => 'GET'],
        // GitHub #78: certificate logo library (admin-only, checked again in the controller)
        ['name' => 'certLogo#index', 'url' => '/api/settings/admin/cert-logos', 'verb' => 'GET'],
        ['name' => 'certLogo#upload', 'url' => '/api/settings/admin/cert-logos', 'verb' => 'POST'],
        ['name' => 'certLogo#rename', 'url' => '/api/settings/admin/cert-logos/{id}', 'verb' => 'PUT'],
        ['name' => 'certLogo#delete', 'url' => '/api/settings/admin/cert-logos/{id}', 'verb' => 'DELETE'],
        ['name' => 'certLogo#image', 'url' => '/api/settings/admin/cert-logos/{id}/image', 'verb' => 'GET'],
        // GitHub #93: certificate background library (admin only)
        ['name' => 'certBackground#index', 'url' => '/api/settings/admin/cert-backgrounds', 'verb' => 'GET'],
        ['name' => 'certBackground#upload', 'url' => '/api/settings/admin/cert-backgrounds', 'verb' => 'POST'],
        ['name' => 'certBackground#rename', 'url' => '/api/settings/admin/cert-backgrounds/{id}', 'verb' => 'PUT'],
        ['name' => 'certBackground#delete', 'url' => '/api/settings/admin/cert-backgrounds/{id}', 'verb' => 'DELETE'],
        ['name' => 'certBackground#image', 'url' => '/api/settings/admin/cert-backgrounds/{id}/image', 'verb' => 'GET'],
        ['name' => 'settings#getTools', 'url' => '/api/settings/tools', 'verb' => 'GET'],
        ['name' => 'settings#saveTools', 'url' => '/api/settings/tools', 'verb' => 'PUT'],
        ['name' => 'settings#getPersonal', 'url' => '/api/settings/personal', 'verb' => 'GET'],
        ['name' => 'settings#savePersonal', 'url' => '/api/settings/personal', 'verb' => 'PUT'],
        ['name' => 'settings#acknowledgeOnboarding', 'url' => '/api/settings/personal/onboarding', 'verb' => 'POST'],
        // GitHub #99: "Nicht mehr anzeigen" in the archive confirmation, per user
        ['name' => 'settings#saveArchiveConfirm', 'url' => '/api/settings/personal/archive-confirm', 'verb' => 'PUT'],
        // GitHub #66: "Automatisch abspielen" and "Töne" of the question player, per user
        ['name' => 'settings#saveQuestionMedia', 'url' => '/api/settings/personal/question-media', 'verb' => 'PUT'],

        // VirtuProf
        ['name' => 'virtuProf#getState', 'url' => '/api/virtuprof/state', 'verb' => 'GET'],
        ['name' => 'virtuProf#dismiss', 'url' => '/api/virtuprof/dismiss', 'verb' => 'POST'],
        ['name' => 'virtuProf#setEnabled', 'url' => '/api/virtuprof/enabled', 'verb' => 'PUT'],
        ['name' => 'virtuProf#setLanguage', 'url' => '/api/virtuprof/language', 'verb' => 'PUT'],
        ['name' => 'virtuProf#savePreferences', 'url' => '/api/virtuprof/preferences', 'verb' => 'PUT'],
        ['name' => 'virtuProf#markVisited', 'url' => '/api/virtuprof/guide-visit', 'verb' => 'POST'],
        ['name' => 'virtuProf#interviewTurn', 'url' => '/api/virtuprof/interview-turn', 'verb' => 'POST'],
        ['name' => 'virtuProf#chat', 'url' => '/api/virtu-prof/chat', 'verb' => 'POST'],
        ['name' => 'virtuProf#getChatHistory', 'url' => '/api/virtu-prof/chat-history', 'verb' => 'GET'],
        ['name' => 'virtuProf#clearChatHistory', 'url' => '/api/virtu-prof/chat-history', 'verb' => 'DELETE'],

        // Support Tickets
        ['name' => 'supportTicket#create', 'url' => '/api/support-tickets', 'verb' => 'POST'],
        ['name' => 'supportTicket#mine', 'url' => '/api/support-tickets', 'verb' => 'GET'],
        ['name' => 'supportTicket#adminList', 'url' => '/api/settings/admin/support-tickets', 'verb' => 'GET'],
        ['name' => 'supportTicket#answer', 'url' => '/api/settings/admin/support-tickets/{id}/answer', 'verb' => 'POST'],
        ['name' => 'supportTicket#approveDraft', 'url' => '/api/settings/admin/support-tickets/{id}/approve-draft', 'verb' => 'POST'],
        // GitHub #59: archive and delete technical tickets; who is told of new ones
        ['name' => 'supportTicket#archiveAdminTicket', 'url' => '/api/settings/admin/support-tickets/{id}/archive', 'verb' => 'POST'],
        ['name' => 'supportTicket#restoreAdminTicket', 'url' => '/api/settings/admin/support-tickets/{id}/restore', 'verb' => 'POST'],
        ['name' => 'supportTicket#deleteAdminTicket', 'url' => '/api/settings/admin/support-tickets/{id}', 'verb' => 'DELETE'],
        ['name' => 'ticketRecipients#get', 'url' => '/api/settings/admin/ticket-recipients', 'verb' => 'GET'],
        ['name' => 'ticketRecipients#save', 'url' => '/api/settings/admin/ticket-recipients', 'verb' => 'PUT'],
        ['name' => 'ticketRecipients#search', 'url' => '/api/settings/admin/ticket-recipient-search', 'verb' => 'GET'],

        // AI Generation
        ['name' => 'ai#available', 'url' => '/api/ai/available', 'verb' => 'GET'],
        ['name' => 'ai#generate', 'url' => '/api/ai/generate', 'verb' => 'POST'],
        ['name' => 'ai#status', 'url' => '/api/ai/status/{taskId}', 'verb' => 'GET'],
        ['name' => 'ai#import', 'url' => '/api/ai/import/{taskId}', 'verb' => 'POST'],
        ['name' => 'ai#explain', 'url' => '/api/ai/explain', 'verb' => 'POST'],

        // Duels
        ['name' => 'duel#create', 'url' => '/api/duels', 'verb' => 'POST'],
        ['name' => 'duel#invite', 'url' => '/api/duel-invites', 'verb' => 'POST'],
        ['name' => 'duel#invites', 'url' => '/api/duel-invites', 'verb' => 'GET'],
        ['name' => 'duel#acceptInvite', 'url' => '/api/duel-invites/{id}/accept', 'verb' => 'POST'],
        ['name' => 'duel#declineInvite', 'url' => '/api/duel-invites/{id}/decline', 'verb' => 'POST'],
        ['name' => 'duel#cancelInvite', 'url' => '/api/duel-invites/{id}/cancel', 'verb' => 'POST'],
        ['name' => 'duel#opponents', 'url' => '/api/courses/{courseId}/duel-opponents', 'verb' => 'GET'],
        ['name' => 'duel#join', 'url' => '/api/duels/{code}/join', 'verb' => 'POST'],
        ['name' => 'duel#ready', 'url' => '/api/duels/{code}/ready', 'verb' => 'POST'],
        ['name' => 'duel#state', 'url' => '/api/duels/{code}/state', 'verb' => 'GET'],
        ['name' => 'duel#answer', 'url' => '/api/duels/{code}/answer', 'verb' => 'POST'],
        ['name' => 'duel#rematch', 'url' => '/api/duels/{code}/rematch', 'verb' => 'POST'],
        ['name' => 'sse#duelStream', 'url' => '/api/sse/duel/{code}', 'verb' => 'GET'],

        // Leagues
        ['name' => 'league#create', 'url' => '/api/courses/{courseId}/leagues', 'verb' => 'POST'],
        ['name' => 'league#active', 'url' => '/api/courses/{courseId}/leagues/active', 'verb' => 'GET'],
        ['name' => 'league#start', 'url' => '/api/courses/{courseId}/leagues/{id}/start', 'verb' => 'POST'],
        ['name' => 'league#finish', 'url' => '/api/courses/{courseId}/leagues/{id}/finish', 'verb' => 'POST'],
        ['name' => 'league#challenge', 'url' => '/api/courses/{courseId}/leagues/{id}/challenge/{opponentUid}', 'verb' => 'POST'],
        ['name' => 'league#accept', 'url' => '/api/courses/{courseId}/leagues/{id}/challenges/{challengeId}/accept', 'verb' => 'POST'],
        ['name' => 'league#table', 'url' => '/api/courses/{courseId}/leagues/{id}/table', 'verb' => 'GET'],
        ['name' => 'league#cl', 'url' => '/api/courses/{courseId}/leagues/{id}/cl', 'verb' => 'GET'],

        // Feed
        ['name' => 'feed#index', 'url' => '/api/feed', 'verb' => 'GET'],
        ['name' => 'feed#courseFeed', 'url' => '/api/courses/{courseId}/feed', 'verb' => 'GET'],

        // Course Management
        ['name' => 'course#role', 'url' => '/api/role', 'verb' => 'GET'],
        ['name' => 'course#index', 'url' => '/api/courses', 'verb' => 'GET'],
        ['name' => 'course#show', 'url' => '/api/courses/{courseId}', 'verb' => 'GET'],
        ['name' => 'course#create', 'url' => '/api/courses', 'verb' => 'POST'],
        ['name' => 'course#update', 'url' => '/api/courses/{courseId}', 'verb' => 'PUT'],
        ['name' => 'course#destroy', 'url' => '/api/courses/{courseId}', 'verb' => 'DELETE'],
        ['name' => 'course#listPools', 'url' => '/api/courses/{courseId}/pools', 'verb' => 'GET'],
        ['name' => 'course#addPool', 'url' => '/api/courses/{courseId}/pools', 'verb' => 'POST'],
        ['name' => 'course#updatePool', 'url' => '/api/courses/{courseId}/pools/{poolId}', 'verb' => 'PUT'],
        ['name' => 'course#removePool', 'url' => '/api/courses/{courseId}/pools/{poolId}', 'verb' => 'DELETE'],
        ['name' => 'course#listMembers', 'url' => '/api/courses/{courseId}/members', 'verb' => 'GET'],
        // GitHub #35: enrolment (canonical uid, 404/409, bulk + group snapshot, picker search)
        ['name' => 'courseMember#add', 'url' => '/api/courses/{courseId}/members', 'verb' => 'POST'],
        ['name' => 'courseMember#bulk', 'url' => '/api/courses/{courseId}/members/bulk', 'verb' => 'POST'],
        ['name' => 'courseMember#search', 'url' => '/api/courses/{courseId}/member-search', 'verb' => 'GET'],
        ['name' => 'course#removeMember', 'url' => '/api/courses/{courseId}/members/{memberId}', 'verb' => 'DELETE'],
        // GitHub #84 / #87: the instructor opens a new certification cycle for a stuck learner
        ['name' => 'certificationCycle#states', 'url' => '/api/courses/{courseId}/certification-cycles', 'verb' => 'GET'],
        ['name' => 'certificationCycle#open', 'url' => '/api/courses/{courseId}/members/{memberId}/new-cycle', 'verb' => 'POST'],
        ['name' => 'course#enroll', 'url' => '/api/courses/{courseId}/enroll', 'verb' => 'POST'],
        ['name' => 'course#progress', 'url' => '/api/courses/{courseId}/progress', 'verb' => 'GET'],
        ['name' => 'course#myProgress', 'url' => '/api/courses/{courseId}/my-progress', 'verb' => 'GET'],
        ['name' => 'course#leaderboard', 'url' => '/api/courses/{courseId}/leaderboard', 'verb' => 'GET'],
        ['name' => 'course#atRisk', 'url' => '/api/courses/{courseId}/at-risk', 'verb' => 'GET'],
        ['name' => 'course#exportAtRiskCsv', 'url' => '/api/courses/{courseId}/at-risk/export/csv', 'verb' => 'GET'],
        ['name' => 'certificateReport#certReport', 'url' => '/api/courses/{courseId}/cert-report', 'verb' => 'GET'],
        ['name' => 'certificateReport#exportCertReportCsv', 'url' => '/api/courses/{courseId}/cert-report/export/csv', 'verb' => 'GET'],
        ['name' => 'certificateReport#coverageReport', 'url' => '/api/courses/{courseId}/cert-coverage', 'verb' => 'GET'],
        ['name' => 'certificateReport#exportCoverageCsv', 'url' => '/api/courses/{courseId}/cert-coverage/export/csv', 'verb' => 'GET'],
        // GitHub #42: instructor copies of this course's certificates (view / learner file / filtered ZIP)
        ['name' => 'courseCertificate#exportZip', 'url' => '/api/courses/{courseId}/cert-report/export/zip', 'verb' => 'GET'],
        ['name' => 'courseCertificate#show', 'url' => '/api/courses/{courseId}/certificates/{verificationId}', 'verb' => 'GET'],
        ['name' => 'courseCertificate#download', 'url' => '/api/courses/{courseId}/certificates/{verificationId}/download', 'verb' => 'GET'],
        // Phase 163-05: team-lead group compliance report (RBAC-02)
        ['name' => 'certificateReport#groupReport', 'url' => '/api/courses/{courseId}/group-report', 'verb' => 'GET'],
        ['name' => 'certificateReport#myTeamLeadScopes', 'url' => '/api/my-team-lead-scopes', 'verb' => 'GET'],
        // Phase 163-06: mandatory compliance reminder (RBAC-04) — 2nd IDOR surface, re-validates lead+membership
        ['name' => 'certificateReport#remindMember', 'url' => '/api/courses/{courseId}/group-report/remind', 'verb' => 'POST'],
        ['name' => 'course#studentDetail', 'url' => '/api/courses/{courseId}/students/{studentId}', 'verb' => 'GET'],
        ['name' => 'course#getCurriculumScope', 'url' => '/api/courses/{courseId}/curriculum-scope', 'verb' => 'GET'],
        ['name' => 'course#updateCurriculumScope', 'url' => '/api/courses/{courseId}/curriculum-scope', 'verb' => 'PUT'],
        ['name' => 'course#dashboard', 'url' => '/api/instructor/dashboard', 'verb' => 'GET'],
        ['name' => 'course#chapterHeatmap', 'url' => '/api/courses/{courseId}/chapter-heatmap', 'verb' => 'GET'],
        ['name' => 'course#weakQuestions', 'url' => '/api/courses/{courseId}/weak-questions', 'verb' => 'GET'],
        ['name' => 'course#poolAnswerStats', 'url' => '/api/pools/{poolId}/answer-stats', 'verb' => 'GET'],
        ['name' => 'course#setQuestionOverride', 'url' => '/api/courses/{courseId}/questions/{questionId}/override', 'verb' => 'POST'],
        ['name' => 'course#courseDashboard', 'url' => '/api/courses/{courseId}/dashboard', 'verb' => 'GET'],
        ['name' => 'course#getAnnouncements', 'url' => '/api/courses/{courseId}/announcements', 'verb' => 'GET'],
        ['name' => 'course#createAnnouncement', 'url' => '/api/courses/{courseId}/announcements', 'verb' => 'POST'],
        ['name' => 'course#deleteAnnouncement', 'url' => '/api/courses/{courseId}/announcements/{announcementId}', 'verb' => 'DELETE'],
        ['name' => 'course#updateAnnouncement', 'url' => '/api/courses/{courseId}/announcements/{announcementId}', 'verb' => 'PUT'],
        ['name' => 'course#updateExamDate', 'url' => '/api/courses/{courseId}/exam-date', 'verb' => 'PATCH'],
        ['name' => 'supportTicket#instructorList', 'url' => '/api/courses/{courseId}/support-tickets', 'verb' => 'GET'],
        // GitHub #59: learner questions to the course's instructors, without VirtuProf
        ['name' => 'supportTicket#askCourse', 'url' => '/api/courses/{courseId}/questions', 'verb' => 'POST'],
        ['name' => 'supportTicket#myCourseQuestions', 'url' => '/api/courses/{courseId}/questions/mine', 'verb' => 'GET'],
        // GitHub #59: instructors archive, restore and delete; a learner withdraws an unanswered question
        ['name' => 'supportTicket#openCount', 'url' => '/api/courses/{courseId}/support-tickets/open-count', 'verb' => 'GET'],
        ['name' => 'supportTicket#archiveCourseTicket', 'url' => '/api/courses/{courseId}/support-tickets/{ticketId}/archive', 'verb' => 'POST'],
        ['name' => 'supportTicket#restoreCourseTicket', 'url' => '/api/courses/{courseId}/support-tickets/{ticketId}/restore', 'verb' => 'POST'],
        ['name' => 'supportTicket#deleteCourseTicket', 'url' => '/api/courses/{courseId}/support-tickets/{ticketId}', 'verb' => 'DELETE'],
        ['name' => 'supportTicket#withdrawCourseQuestion', 'url' => '/api/courses/{courseId}/questions/mine/{ticketId}', 'verb' => 'DELETE'],

        // Lernprofil
        ['name' => 'lernprofil#profile', 'url' => '/api/profile', 'verb' => 'GET'],
        ['name' => 'lernprofil#weakestTopics', 'url' => '/api/profile/weakest', 'verb' => 'GET'],
        ['name' => 'lernprofil#lernhistorie', 'url' => '/api/profile/history', 'verb' => 'GET'],
        ['name' => 'lernprofil#skillMap', 'url' => '/api/profile/skill-map', 'verb' => 'GET'],
        ['name' => 'lernprofil#cheatSheet', 'url' => '/api/profile/cheat-sheet', 'verb' => 'GET'],

        // Lernbot Files (Phase 23)
        ['name' => 'lernbotFiles#listFiles', 'url' => '/api/lernbot/files', 'verb' => 'GET'],
        ['name' => 'lernbotFiles#writeNote', 'url' => '/api/lernbot/note', 'verb' => 'POST'],

        // Note Generator (Phase 24)
        ['name' => 'noteGenerator#generate', 'url' => '/api/notes/generate', 'verb' => 'POST'],

        // Starter Pools
        ['name' => 'starterPool#index', 'url' => '/api/starter-pools', 'verb' => 'GET'],
        ['name' => 'starterPool#import', 'url' => '/api/starter-pools/{id}/import', 'verb' => 'POST'],

        // Lernplan + Fortschritt (Phase 25)
        ['name' => 'lernplan#generatePlan', 'url' => '/api/lernbot/plan/generate', 'verb' => 'POST'],
        ['name' => 'lernplan#generateFortschritt', 'url' => '/api/lernbot/fortschritt/generate', 'verb' => 'POST'],

        // Mode Config
        ['name' => 'course#updateModeConfig', 'url' => '/api/courses/{courseId}/mode-config', 'verb' => 'PUT'],
        ['name' => 'course#getTools', 'url' => '/api/courses/{courseId}/tools', 'verb' => 'GET'],
        ['name' => 'course#updateTools', 'url' => '/api/courses/{courseId}/tools', 'verb' => 'PUT'],
        ['name' => 'course#updateCampaignSelection', 'url' => '/api/courses/{courseId}/campaign-selection', 'verb' => 'PATCH'],

        // Certification config + pass status (Phase 154)
        ['name' => 'course#updateCertConfig', 'url' => '/api/courses/{courseId}/cert-config', 'verb' => 'PATCH'],
        // GitHub #43: certificate layout preview + stamp / signature from the instructor's files
        ['name' => 'certLayout#show', 'url' => '/api/courses/{courseId}/cert-layout', 'verb' => 'GET'],
        ['name' => 'certLayout#importImage', 'url' => '/api/courses/{courseId}/cert-layout/images/{kind}', 'verb' => 'POST'],
        ['name' => 'certLayout#removeImage', 'url' => '/api/courses/{courseId}/cert-layout/images/{kind}', 'verb' => 'DELETE'],
        // GitHub #78: the course's logo from the certificate logo library
        ['name' => 'certLayout#logos', 'url' => '/api/courses/{courseId}/cert-layout/logos', 'verb' => 'GET'],
        ['name' => 'certLayout#logoImage', 'url' => '/api/courses/{courseId}/cert-layout/logos/{logoId}', 'verb' => 'GET'],
        ['name' => 'certLayout#selectLogo', 'url' => '/api/courses/{courseId}/cert-layout/logo', 'verb' => 'PUT'],
        // GitHub #93: the course's certificate background
        ['name' => 'certLayout#backgrounds', 'url' => '/api/courses/{courseId}/cert-layout/backgrounds', 'verb' => 'GET'],
        ['name' => 'certLayout#backgroundImage', 'url' => '/api/courses/{courseId}/cert-layout/backgrounds/{backgroundId}', 'verb' => 'GET'],
        ['name' => 'certLayout#selectBackground', 'url' => '/api/courses/{courseId}/cert-layout/background', 'verb' => 'PUT'],
        ['name' => 'course#updatePracticeConfig', 'url' => '/api/courses/{courseId}/practice-exam-config', 'verb' => 'PATCH'],
        ['name' => 'training#startPractice', 'url' => '/api/courses/{courseId}/practice-exam/start', 'verb' => 'POST'],
        ['name' => 'course#getPassStatus',    'url' => '/api/courses/{courseId}/pass-status',  'verb' => 'GET'],

        // Course Schedule (Timeline)
        ['name' => 'course#getSchedule', 'url' => '/api/courses/{courseId}/schedule', 'verb' => 'GET'],
        ['name' => 'course#setSchedule', 'url' => '/api/courses/{courseId}/schedule', 'verb' => 'PUT'],
        ['name' => 'course#deleteSchedule', 'url' => '/api/courses/{courseId}/schedule', 'verb' => 'DELETE'],

        // Course Summary (Phase 104)
        ['name' => 'summary#getSummary', 'url' => '/api/courses/{courseId}/summary', 'verb' => 'GET'],
        ['name' => 'summary#createSnapshot', 'url' => '/api/courses/{courseId}/summary/snapshot', 'verb' => 'POST'],
        ['name' => 'summary#getSnapshot', 'url' => '/api/courses/{courseId}/summary/snapshot', 'verb' => 'GET'],
        ['name' => 'summary#exportCsv', 'url' => '/api/courses/{courseId}/summary/export/csv', 'verb' => 'GET'],
        ['name' => 'summary#generateNarrative', 'url' => '/api/courses/{courseId}/summary/narrative', 'verb' => 'POST'],

        // Classbook (Phase 108-109)
        ['name' => 'classbook#index', 'url' => '/api/courses/{courseId}/classbook', 'verb' => 'GET'],
        ['name' => 'classbook#toggleVisibility', 'url' => '/api/courses/{courseId}/classbook/visibility', 'verb' => 'POST'],
        ['name' => 'classbook#giveKudos', 'url' => '/api/courses/{courseId}/kudos', 'verb' => 'POST'],
        ['name' => 'classbook#exportVcard', 'url' => '/api/courses/{courseId}/classbook/vcard', 'verb' => 'GET'],

        // Gameshow
        ['name' => 'gameshow#create', 'url' => '/api/gameshow', 'verb' => 'POST'],
        ['name' => 'gameshow#history', 'url' => '/api/gameshow/history', 'verb' => 'GET'],
        ['name' => 'gameshow#join', 'url' => '/api/gameshow/{code}/join', 'verb' => 'POST'],
        ['name' => 'gameshow#ready', 'url' => '/api/gameshow/{code}/ready', 'verb' => 'POST'],
        ['name' => 'gameshow#state', 'url' => '/api/gameshow/{code}/state', 'verb' => 'GET'],
        ['name' => 'gameshow#answer', 'url' => '/api/gameshow/{code}/answer', 'verb' => 'POST'],
        ['name' => 'sse#gameshowStream', 'url' => '/api/sse/gameshow/{code}', 'verb' => 'GET'],
        ['name' => 'gameshow#courseLobby', 'url' => '/api/courses/{courseId}/gameshow/lobby', 'verb' => 'GET'],

        // Story-RPG (Phase 32)
        ['name' => 'story#listCampaigns',          'url' => '/api/story/campaigns',                                               'verb' => 'GET'],
        ['name' => 'story#listProgress',           'url' => '/api/story/progress',                                               'verb' => 'GET'],
        ['name' => 'story#startCampaign',          'url' => '/api/story/campaigns/{campaignId}/start',                           'verb' => 'POST'],
        ['name' => 'story#getScene',               'url' => '/api/story/campaigns/{campaignId}/scene',                           'verb' => 'GET'],
        ['name' => 'story#graphStart',             'url' => '/api/story/campaigns/{campaignId}/graph-start',                     'verb' => 'POST'],
        ['name' => 'story#graphScene',             'url' => '/api/story/campaigns/{campaignId}/graph-scene',                     'verb' => 'GET'],
        ['name' => 'story#graphTraverse',          'url' => '/api/story/campaigns/{campaignId}/graph-traverse',                  'verb' => 'POST'],
        ['name' => 'story#graphState',             'url' => '/api/story/campaigns/{campaignId}/graph-state',                     'verb' => 'GET'],
        ['name' => 'story#getSkillCheckQuestions', 'url' => '/api/story/skill-questions', 'verb' => 'GET'],
        ['name' => 'story#makeChoice',             'url' => '/api/story/campaigns/{campaignId}/choice',                          'verb' => 'POST'],
        ['name' => 'story#submitSkillAnswer',      'url' => '/api/story/campaigns/{campaignId}/answer',                          'verb' => 'POST'],
        ['name' => 'story#submitSkillBatch',       'url' => '/api/story/campaigns/{campaignId}/batch',                           'verb' => 'POST'],
        ['name' => 'story#submitFreetext',         'url' => '/api/story/campaigns/{campaignId}/freetext',                        'verb' => 'POST'],

        // Coop Story (Phase 84)
        ['name' => 'coop#create',                  'url' => '/api/v1/coop/sessions',                                             'verb' => 'POST'],
        ['name' => 'coop#join',                    'url' => '/api/v1/coop/sessions/{code}/join',                                 'verb' => 'POST'],
        ['name' => 'coop#lobby',                   'url' => '/api/v1/coop/sessions/{id}/lobby',                                  'verb' => 'GET'],
        ['name' => 'coop#ready',                   'url' => '/api/v1/coop/sessions/{id}/ready',                                  'verb' => 'POST'],
        ['name' => 'coop#state',                   'url' => '/api/v1/coop/sessions/{id}/state',                                  'verb' => 'GET'],
        ['name' => 'coop#vote',                    'url' => '/api/v1/coop/sessions/{id}/vote',                                   'verb' => 'POST'],

        // Document Upload & Extraction (Phase 36)
        ['name' => 'document#setFolder',   'url' => '/api/courses/{courseId}/material-folder',               'verb' => 'POST'],
        ['name' => 'document#getFolder',   'url' => '/api/courses/{courseId}/material-folder',               'verb' => 'GET'],
        ['name' => 'document#scan',        'url' => '/api/courses/{courseId}/documents/scan',                'verb' => 'POST'],
        ['name' => 'document#index',       'url' => '/api/courses/{courseId}/documents',                     'verb' => 'GET'],
        ['name' => 'document#extract',     'url' => '/api/courses/{courseId}/documents/{documentId}/extract', 'verb' => 'POST'],
        ['name' => 'document#extractAll',  'url' => '/api/courses/{courseId}/documents/extract-all',         'verb' => 'POST'],
        // GitHub #90: the instructor's × on an entry whose file left the material folder
        ['name' => 'document#remove',      'url' => '/api/courses/{courseId}/documents/{documentId}',        'verb' => 'DELETE'],
        // GitHub #35: course members open a material file (only from the course's material folder)
        ['name' => 'document#download',    'url' => '/api/courses/{courseId}/documents/{documentId}/download', 'verb' => 'GET'],

        // Course type "notice": text, deadline, publishing, documents and their versions (instructors)
        ['name' => 'notice#show',           'url' => '/api/notices/{courseId}',                                        'verb' => 'GET'],
        ['name' => 'notice#update',         'url' => '/api/notices/{courseId}',                                        'verb' => 'PUT'],
        ['name' => 'notice#publish',        'url' => '/api/notices/{courseId}/publish',                                'verb' => 'POST'],
        ['name' => 'notice#uploadDocument', 'url' => '/api/notices/{courseId}/documents',                              'verb' => 'POST'],
        ['name' => 'notice#publishVersion', 'url' => '/api/notices/{courseId}/documents/{documentId}/versions',        'verb' => 'POST'],
        ['name' => 'notice#versions',       'url' => '/api/notices/{courseId}/documents/{documentId}/versions',        'verb' => 'GET'],
        ['name' => 'notice#me',             'url' => '/api/notices/{courseId}/me',                                     'verb' => 'GET'],
        ['name' => 'notice#assignees',      'url' => '/api/notices/{courseId}/assignees',                              'verb' => 'GET'],
        ['name' => 'notice#addAssignees',   'url' => '/api/notices/{courseId}/assignees',                              'verb' => 'POST'],
        ['name' => 'notice#removeAssignee', 'url' => '/api/notices/{courseId}/assignees/{memberRef}',                  'verb' => 'DELETE'],
        ['name' => 'notice#unlinkGroup',    'url' => '/api/notices/{courseId}/groups/{groupId}',                       'verb' => 'DELETE', 'requirements' => ['groupId' => '.+']],
        ['name' => 'notice#sync',           'url' => '/api/notices/{courseId}/sync',                                   'verb' => 'POST'],
        ['name' => 'notice#report',         'url' => '/api/notices/{courseId}/report',                                 'verb' => 'GET'],
        ['name' => 'notice#exportReportCsv', 'url' => '/api/notices/{courseId}/report/export/csv',                     'verb' => 'GET'],
        ['name' => 'notice#exportReportPdf', 'url' => '/api/notices/{courseId}/report/export/pdf',                     'verb' => 'GET'],
        ['name' => 'notice#remind',         'url' => '/api/notices/{courseId}/remind',                                 'verb' => 'POST'],

        // RAG Knowledge Import (Instructor)
        ['name' => 'rag_import#importText',     'url' => '/api/courses/{courseId}/knowledge/import-text',  'verb' => 'POST'],
        ['name' => 'rag_import#importFile',     'url' => '/api/courses/{courseId}/knowledge/import-file',  'verb' => 'POST'],
        ['name' => 'rag_import#listImported',   'url' => '/api/courses/{courseId}/knowledge',              'verb' => 'GET'],
        ['name' => 'rag_import#deleteImported', 'url' => '/api/courses/{courseId}/knowledge/{title}',      'verb' => 'DELETE'],
        // audit #93: title as query parameter, so a title with '/' can be deleted
        ['name' => 'rag_import#deleteImportedByQuery', 'url' => '/api/courses/{courseId}/knowledge', 'verb' => 'DELETE'],

        // Knowledge folders for the voice tutor (course leads; Nextcloud folders by file id)
        ['name' => 'knowledge_folder#index',   'url' => '/api/courses/{courseId}/knowledge-folders',                       'verb' => 'GET'],
        ['name' => 'knowledge_folder#create',  'url' => '/api/courses/{courseId}/knowledge-folders',                       'verb' => 'POST'],
        ['name' => 'knowledge_folder#destroy', 'url' => '/api/courses/{courseId}/knowledge-folders/{folderId}',            'verb' => 'DELETE'],
        ['name' => 'knowledge_folder#reindex', 'url' => '/api/courses/{courseId}/knowledge-folders/{folderId}/reindex',    'verb' => 'POST'],

        // Pool Generator (Phase 145)
        ['name' => 'pool_generator#providerInfo', 'url' => '/api/pool-generator/provider-info', 'verb' => 'GET'],
        ['name' => 'pool_generator#fromText', 'url' => '/api/pool-generator/from-text', 'verb' => 'POST'],
        ['name' => 'pool_generator#fromFile', 'url' => '/api/pool-generator/from-file', 'verb' => 'POST'],
        ['name' => 'pool_generator#createPool', 'url' => '/api/pool-generator/create-pool', 'verb' => 'POST'],

        // Course Archive & Snapshots (Phase 147)
        ['name' => 'course#archiveCourse', 'url' => '/api/courses/{courseId}/archive', 'verb' => 'POST'],
        ['name' => 'course#listSnapshots', 'url' => '/api/courses/{courseId}/snapshots', 'verb' => 'GET'],
        ['name' => 'course#showSnapshot', 'url' => '/api/courses/{courseId}/snapshots/{snapshotId}', 'verb' => 'GET'],

        // Maintenance Mode (Post-Course Retention)
        ['name' => 'maintenance#toggle', 'url' => '/api/courses/{courseId}/maintenance', 'verb' => 'PATCH'],
        ['name' => 'maintenance#queue', 'url' => '/api/maintenance/queue', 'verb' => 'GET'],
        ['name' => 'maintenance#stats', 'url' => '/api/maintenance/stats', 'verb' => 'GET'],

        // Schwarmgedaechtnis (Student Contributions + Moderation)
        ['name' => 'rag_import#contributeNote',   'url' => '/api/courses/{courseId}/knowledge/contribute',          'verb' => 'POST'],
        ['name' => 'rag_import#myContributions',  'url' => '/api/courses/{courseId}/knowledge/my-contributions',    'verb' => 'GET'],
        ['name' => 'rag_import#listPending',      'url' => '/api/courses/{courseId}/knowledge/pending',             'verb' => 'GET'],
        ['name' => 'rag_import#moderate',         'url' => '/api/courses/{courseId}/knowledge/moderate/{chunkId}',  'verb' => 'POST'],

        // Issuer did:web document (Phase 155) — public, unauthenticated
        ['name' => 'did#index', 'url' => '/did.json', 'verb' => 'GET'],

        // Student certificates (Phase 155) — authenticated, owner-scoped (public verify = Phase 157)
        ['name' => 'certificate#index',    'url' => '/api/certificates',                          'verb' => 'GET'],
        ['name' => 'certificate#show',     'url' => '/api/certificates/{verificationId}',         'verb' => 'GET'],
        ['name' => 'certificate#download', 'url' => '/api/certificates/{verificationId}/download', 'verb' => 'GET'], // ?format=jsonld(default)|jwt
        ['name' => 'certificate#revoke',   'url' => '/api/certificates/{verificationId}/revoke',   'verb' => 'POST'], // instructor-owner-gated revoke (VERIFY-05)

        // Auditor export (Phase 161, AUDIT-07) — group-gated (#[NoAdminRequired] + learning-auditors),
        // NOT admin. page = self-contained filter UI; events/sig/report = deterministic JSONL + detached
        // Ed25519 sig + printable HTML report.
        ['name' => 'audit_export#page',   'url' => '/audit/export',        'verb' => 'GET'],
        ['name' => 'audit_export#events', 'url' => '/audit/export/events', 'verb' => 'GET'],
        ['name' => 'audit_export#sig',    'url' => '/audit/export/sig',    'verb' => 'GET'],
        ['name' => 'audit_export#report', 'url' => '/audit/export/report', 'verb' => 'GET'],

        // Video-/Material-Gating (Phase 162) — all endpoints registered up-front (contracts-first)
        // so Wave 2/3 controllers implement them without ever editing routes.php (no parallel conflict).
        // Routes referencing not-yet-existing controllers are inert until hit (NC resolves controllers
        // at request time; app boot / occ upgrade does not instantiate them).
        ['name' => 'videoStream#show',        'url' => '/api/video-stream/{contentId}',       'verb' => 'GET'],
        ['name' => 'videoProgress#heartbeat', 'url' => '/api/video-progress/heartbeat',       'verb' => 'POST'],
        ['name' => 'videoProgress#complete',  'url' => '/api/video-progress/complete',        'verb' => 'POST'],
        ['name' => 'videoProgress#documentRead', 'url' => '/api/video-progress/document-read', 'verb' => 'POST'],
        ['name' => 'videoProgress#courseStatus', 'url' => '/api/video-progress/course/{courseId}', 'verb' => 'GET'],
        ['name' => 'courseVideo#index',       'url' => '/api/courses/{courseId}/videos',      'verb' => 'GET'],
        ['name' => 'courseVideo#create',      'url' => '/api/courses/{courseId}/videos',      'verb' => 'POST'],
        ['name' => 'courseVideo#update',      'url' => '/api/course-videos/{id}',             'verb' => 'PUT'],
        ['name' => 'courseVideo#destroy',     'url' => '/api/course-videos/{id}',             'verb' => 'DELETE'],
        ['name' => 'courseVideo#requestReconfirm', 'url' => '/api/course-videos/{id}/reconfirm', 'verb' => 'POST'],
        ['name' => 'courseVideo#setDocumentsRequired', 'url' => '/api/courses/{courseId}/required-documents', 'verb' => 'PUT'],
        ['name' => 'course#setVideoGate',     'url' => '/api/courses/{courseId}/video-gate',  'verb' => 'PUT'],

    ]
];
