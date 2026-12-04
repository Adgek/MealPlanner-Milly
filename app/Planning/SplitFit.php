<?php

namespace App\Planning;

/**
 * What a dinner would do to the window's bulk packs if it went on a night (MM-11).
 *
 * The picker's question, not something stored.
 */
enum SplitFit
{
    /** It would split a pack with another dinner, and the raw half keeps. */
    case KeepsRaw;

    /** It would split a pack, but the second half would fall past the fridge life. */
    case PastFridgeLife;

    /** It would split nothing. */
    case Unpaired;
}
