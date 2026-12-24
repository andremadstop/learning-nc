import { translate as t } from '@nextcloud/l10n'

/**
 * Course type "notice": the error codes of NoticeController ({error: code}) in words. The codes are
 * stable; the server never sends a translated text. Unknown codes and network errors get a
 * general message, never an empty one.
 *
 * @param {object} error - an axios error (response.status, response.data.error, response.data.max_mb / max / max_rows)
 * @return {string}
 */
export function noticeErrorText(error) {
	const data = error?.response?.data || {}
	switch (data.error) {
	case 'invalid_type':
		return t('learning', 'Nur PDF- und Markdown-Dateien (.pdf, .md) sind möglich.')
	case 'invalid_pdf':
		return t('learning', 'Die Datei ist kein gültiges PDF.')
	case 'empty_file':
		return t('learning', 'Die Datei ist leer.')
	case 'too_large':
		return t('learning', 'Die Datei ist zu groß (höchstens {max} MB).', { max: data.max_mb ?? '?' })
	case 'invalid_name':
		return t('learning', 'Der Dateiname ist nicht erlaubt. Bitte ohne Ordnerangaben und ohne Punkt am Anfang.')
	case 'exists_use_new_version':
		return t('learning', 'Ein Dokument mit diesem Namen gibt es schon. Lade dafür eine neue Version hoch.')
	case 'type_mismatch':
		return t('learning', 'Die neue Version muss denselben Dateityp haben wie das Dokument.')
	case 'identical':
		return t('learning', 'Die Datei ist unverändert.')
	case 'file_missing':
		return t('learning', 'Die Datei fehlt in Dateien. Lade sie als neue Version wieder hoch.')
	case 'file_changed':
		return t('learning', 'Die Datei wurde in Dateien geändert. Lade die gültige Fassung als neue Version hoch.')
	case 'files_edit_registered':
		return t('learning', 'Nicht hochgeladen: Das Dokument wurde direkt in Dateien geändert. Diese Änderung ist jetzt als Version {n} gespeichert. Lade deine Datei noch einmal hoch, wenn sie diese Version ersetzen soll.', { n: data.version_no ?? '?' })
	case 'busy':
		return t('learning', 'Gerade wird dieser Aushang an anderer Stelle geändert. Bitte versuche es gleich noch einmal.')
	case 'version_conflict':
		return t('learning', 'Gerade wurde eine andere Version veröffentlicht. Bitte lade die Seite neu und versuche es noch einmal.')
	case 'no_file':
	case 'upload_failed':
		return t('learning', 'Die Datei konnte nicht hochgeladen werden.')
	case 'note_too_long':
		return t('learning', 'Die Änderungsnotiz ist zu lang (höchstens 2000 Zeichen).')
	case 'title_too_long':
		return t('learning', 'Der Titel ist zu lang (höchstens 255 Zeichen).')
	case 'body_too_long':
		return t('learning', 'Der Text ist zu lang (höchstens 20000 Zeichen).')
	case 'invalid_deadline':
		return t('learning', 'Die Frist muss zwischen 1 und 365 Tagen liegen.')
	case 'invalid_reminder_offsets':
		return t('learning', 'Erinnerungen: höchstens 5 Werte von 0 bis 60, durch Komma getrennt.')
	case 'no_document':
		return t('learning', 'Zum Veröffentlichen fehlt noch ein Dokument.')
	case 'already_published':
		return t('learning', 'Der Aushang ist bereits veröffentlicht.')
	case 'too_many':
		return t('learning', 'Bitte höchstens {max} Personen auf einmal zuweisen.', { max: data.max ?? 200 })
	case 'assigned_via_group':
		return t('learning', 'Diese Person ist über eine Gruppe zugewiesen und kann hier nicht einzeln entfernt werden.')
	case 'too_many_groups':
		return t('learning', 'Bitte höchstens {max} Gruppen auf einmal zuweisen.', { max: data.max ?? 20 })
	case 'invalid_group_ids':
	case 'invalid_user_ids':
		return t('learning', 'Die Auswahl ist ungültig. Bitte wähle Personen oder Gruppen aus der Suche.')
	case 'not_published':
		return t('learning', 'Der Aushang ist noch nicht veröffentlicht.')
	case 'archived':
		return t('learning', 'Der Aushang ist archiviert und wird nicht mehr abgeglichen.')
	case 'not_found':
		return t('learning', 'Das gibt es nicht mehr. Bitte lade die Seite neu.')
	case 'too_many_rows':
		return t('learning', 'Der Bericht hat mehr als {max} Zeilen für ein PDF. Bitte filtere ihn zuerst nach Status oder Dokument, oder exportiere ihn als CSV.', { max: data.max_rows ?? 20000 })
	case 'pdf_unavailable':
		return t('learning', 'Diese Installation kann gerade kein PDF erstellen. Bitte exportiere den Bericht als CSV.')
	case 'forbidden':
		return t('learning', 'Das dürfen nur die Lehrkräfte dieses Aushangs.')
	default:
		return t('learning', 'Das hat nicht geklappt. Bitte versuche es noch einmal.')
	}
}
