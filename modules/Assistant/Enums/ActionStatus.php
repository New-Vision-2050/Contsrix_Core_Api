<?php

declare(strict_types=1);

namespace Modules\Assistant\Enums;

enum ActionStatus: string
{
    case PENDING = 'pending';
    case RUNNING = 'running';
    case DONE = 'done';
    case CANCELLED = 'cancelled';
    case FAILED = 'failed';
    case EXPIRED = 'expired';

    /** What the model is told when the user writes again. */
    public function forModel(): string
    {
        return match ($this) {
            self::PENDING => 'لم يضغط المستخدم على كارت التأكيد بعد، ولم يُنفذ شيء',
            self::RUNNING => 'الكارت الأخير قيد التنفيذ',
            self::DONE => 'أكد المستخدم الكارت الأخير وتم تنفيذه، ولا يوجد كارت الآن. لأي طلب جديد استدعِ الأداة ولا تسأل. «التاني» هو السجل الآخر المذكور في المحادثة، لا الذي انتهى الآن، فاكتب اسمه. ومعلومة جديدة عن نفس السجل تعني action=edit',
            self::CANCELLED => 'ألغى المستخدم الكارت الأخير ولم يُنفذ شيء',
            self::FAILED => 'أكد المستخدم الكارت الأخير لكن التنفيذ فشل',
            self::EXPIRED => 'انتهت مهلة الكارت الأخير ولم يُنفذ شيء',
        };
    }
}
