<?php

declare(strict_types=1);

namespace Modules\Assistant\Enums;

enum FieldKind
{
    case TEXT;
    case EMAIL;
    case PHONE;
    case NUMBER;
    case YES_NO;
    case DATE;
    /** Every year on the same day, sent as "09-23". */
    case MONTH_DAY;
    case CHOICE;
    /** Another record, by its name. */
    case LOOKUP;
    case LOOKUPS;
    /** Not for the user: sent as it is, because the screen sends it too. */
    case SILENT;
}
