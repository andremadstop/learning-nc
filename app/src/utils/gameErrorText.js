/**
 * Texts for the errors of the duel, gameshow and coop endpoints. Their services answer with
 * English messages (GameErrorResponse passes them on), which used to appear as they are. An
 * unknown message is still shown; without one the caller's fallback is used.
 */
const TEXTS = {
	'Session is no longer open for joining': () => t('learning', 'Diese Partie läuft schon oder ist beendet. Neue Mitspielende können nicht mehr beitreten.'),
	'Duel is no longer open for joining': () => t('learning', 'Diese Partie läuft schon oder ist beendet. Neue Mitspielende können nicht mehr beitreten.'),
	'Duel already has an opponent': () => t('learning', 'Diese Partie ist schon voll.'),
	'Session is full': () => t('learning', 'Diese Partie ist schon voll.'),
	'Please accept the duel invitation first': () => t('learning', 'Du wurdest zu diesem Duell eingeladen. Nimm zuerst die Einladung an.'),
	'Not found': () => t('learning', 'Diese Partie gibt es nicht oder nicht mehr. Prüfe den Code.'),
	'You are not a participant in this duel': () => t('learning', 'Du spielst in dieser Partie nicht mit.'),
	'You are not a participant in this session': () => t('learning', 'Du spielst in dieser Partie nicht mit.'),
	'You have already joined this session': () => t('learning', 'Du bist dieser Partie schon beigetreten.'),
	'You have been removed from this session': () => t('learning', 'Du warst zu lange weg und bist aus dieser Partie ausgeschieden.'),
	'You have been eliminated from this session': () => t('learning', 'Du bist eliminiert und schaust jetzt zu.'),
	'You already answered this question': () => t('learning', 'Du hast diese Frage schon beantwortet.'),
	'Question has not started yet': () => t('learning', 'Die Frage hat noch nicht begonnen.'),
	'Duel is not active': () => t('learning', 'Diese Partie läuft gerade nicht.'),
	'Duel is not ready yet': () => t('learning', 'Diese Partie läuft gerade nicht.'),
	'Session is not active': () => t('learning', 'Diese Partie läuft gerade nicht.'),
	'Session is not in waiting state': () => t('learning', 'Diese Partie hat schon begonnen.'),
	'Ready can only be changed while the session is in the lobby': () => t('learning', 'Diese Partie hat schon begonnen.'),
	'Voting is only available during an active coop session': () => t('learning', 'Diese Partie läuft gerade nicht.'),
	'Selected edge is not available for the current scene': () => t('learning', 'Diese Entscheidung ist in der aktuellen Szene nicht mehr möglich.'),
	'Only the host can end this session': () => t('learning', 'Nur der Host kann die Coop-Session beenden.'),
	'Not available during active exam': () => t('learning', 'Während deiner laufenden Prüfung mit diesem Pool kannst du hier nicht mitspielen.'),
	'Pool not found or no access': () => t('learning', 'Du hast keinen Zugriff auf den Pool dieser Partie.'),
	'Required pools must be completed first': () => t('learning', 'Schließe zuerst die Pflicht-Pools ab.'),
	'No questions available in this pool': () => t('learning', 'Dieser Pool hat keine passenden Fragen für ein Spiel. Es braucht Fragen mit genau einer richtigen Antwort.'),
	'No questions available for this course pool filter': () => t('learning', 'Dieser Pool hat keine passenden Fragen für ein Spiel. Es braucht Fragen mit genau einer richtigen Antwort.'),
	'Opponent not available': () => t('learning', 'Die andere Person kann gerade nicht spielen.'),
	'Selected opponent is not available for course duels': () => t('learning', 'Die andere Person kann gerade nicht spielen.'),
	'Session code is required': () => t('learning', 'Bitte gib einen Session-Code ein.'),
	'You cannot invite yourself': () => t('learning', 'Du kannst dich nicht selbst einladen.'),
	'No pools available in this course': () => t('learning', 'In diesem Kurs gibt es keinen Pool, mit dem du spielen kannst.'),
	'Duel must be finished or expired to request a rematch': () => t('learning', 'Eine Revanche geht erst, wenn das Duell zu Ende ist.'),
	'There is already an active duel invitation between these learners': () => t('learning', 'Zwischen euch gibt es schon eine offene Duell-Einladung.'),
}

/**
 * @param {object} error the axios error
 * @param {string} fallback translated text for an answer without a usable message
 * @return {string}
 */
export function gameErrorText(error, fallback) {
	const message = error?.response?.data?.error
	if (!message || message === 'Internal error') {
		return fallback
	}
	return Object.hasOwn(TEXTS, message) ? TEXTS[message]() : message
}
