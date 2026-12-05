<?php

namespace App\Enums;

/**
 * Why a kitchen project was put on a prep block (MM-12).
 *
 * Stored on the placement (`plan_projects.reason`), as a string cast to this
 * enum, so the page can say why without re-deriving it from a project that has
 * moved on since — once it is done, `last_done_on` no longer says why it was due.
 * The words are worded on the way out (App\Kitchen\ProjectCard).
 */
enum ProjectDueReason: string
{
    /** It has never been done, so it is due from the start. */
    case NeverDone = 'never_done';

    /** Its "every X days" came round. */
    case Due = 'due';

    /** Not due on the calendar yet, but the freezer meal it restocks ran low. */
    case StashLow = 'stash_low';
}
