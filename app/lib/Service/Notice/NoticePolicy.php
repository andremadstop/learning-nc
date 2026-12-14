<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Db\Course;

/**
 * Which course type a course has, and the guard for actions a notice course does not offer.
 *
 * A notice course has documents to read and confirm and nothing else: no pools, exams,
 * certificates, practice exams, learning or game modes, no material folder of the instructor's
 * choosing and no self-enrolment. Every endpoint that would change one of those calls
 * assertNotNotice() after it has loaded the course and checked the caller, so a stranger still
 * gets 403/404 and learns nothing about the course type. Normal courses are not affected.
 */
final class NoticePolicy {
    public const COURSE_TYPE_COURSE = 'course';
    public const COURSE_TYPE_NOTICE = 'notice';

    public static function isNotice(Course $course): bool {
        return $course->getCourseType() === self::COURSE_TYPE_NOTICE;
    }

    /**
     * @throws CourseTypeException the course is a notice course
     */
    public static function assertNotNotice(Course $course): void {
        if (self::isNotice($course)) {
            throw new CourseTypeException();
        }
    }
}
