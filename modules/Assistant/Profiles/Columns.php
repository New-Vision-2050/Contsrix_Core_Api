<?php

declare(strict_types=1);

namespace Modules\Assistant\Profiles;

/** Which column of a table holds which field. The model is asked only about the titles that are not known here. */
final class Columns
{
    /** Where a date column without a name of its own belongs to the document before it. */
    private const DOCUMENTS = ['identity', 'passport', 'border_number', 'work_permit'];

    private const START = ['تاريخ الاصدار', 'اصدار', 'تاريخ البدايه', 'issue date', 'date of issue', 'start date'];

    private const END = ['تاريخ الانتهاء', 'انتهاء', 'تاريخ النهايه', 'صالح حتي', 'expiry date', 'expiry', 'expiration date', 'date of expiry', 'end date', 'valid until'];

    /** The parts of a name, in their order. */
    public const NAME_PARTS = ['personal.first_name', 'personal.second_name', 'personal.third_name', 'personal.last_name'];

    /** Only for finding the employee. */
    public const JOB_CODE = 'match.job_code';

    private const FIELDS = [
        self::JOB_CODE => ['الرقم الوظيفي', 'رقم الموظف', 'كود الموظف', 'كود الوظيفه', 'employee id', 'employee number', 'employee no', 'employee code', 'job code', 'emp id', 'staff id'],
        'personal.name' => ['الاسم', 'اسم الموظف', 'الاسم الكامل', 'الاسم بالكامل', 'الاسم الثلاثي', 'الاسم الرباعي', 'الاسم بالعربي', 'الاسم عربي', 'اسم الموظف بالعربي', 'name', 'full name', 'employee name', 'employee', 'arabic name', 'name ar'],
        'personal.first_name' => ['الاسم الاول', 'first name'],
        'personal.second_name' => ['اسم الاب', 'الاسم الثاني', 'middle name', 'second name', 'father name'],
        'personal.third_name' => ['اسم الجد', 'الاسم الثالث', 'third name', 'grandfather name'],
        'personal.last_name' => ['الاسم الاخير', 'اسم العائله', 'اللقب العائلي', 'العائله', 'last name', 'family name', 'surname'],
        'personal.nickname' => ['اللقب', 'الكنيه', 'اسم الشهره', 'nickname'],
        'personal.sex' => ['النوع', 'الجنس', 'gender', 'sex'],
        'personal.birth_date' => ['تاريخ الميلاد', 'الميلاد', 'تاريخ الولاده', 'تاريخ الميلاد ميلادي', 'تاريخ الميلاد هجري', 'birth date', 'date of birth', 'birthdate', 'birthday', 'dob'],
        'personal.nationality' => ['الجنسيه', 'nationality', 'citizenship'],
        'identity.number' => ['رقم الهويه', 'الهويه', 'الهويه الوطنيه', 'رقم الهويه الوطنيه', 'رقم الهويه الاقامه', 'الرقم القومي', 'السجل المدني', 'رقم السجل المدني', 'رقم البطاقه', 'رقم الاقامه', 'الاقامه', 'national id', 'id number', 'id no', 'identity', 'identity number', 'iqama', 'iqama no', 'iqama number', 'iqama id', 'residence number'],
        'identity.start_date' => ['تاريخ اصدار الهويه', 'تاريخ اصدار الاقامه', 'id issue date', 'iqama issue date'],
        'identity.end_date' => ['تاريخ انتهاء الهويه', 'انتهاء الهويه', 'تاريخ انتهاء الاقامه', 'انتهاء الاقامه', 'id expiry', 'id expiry date', 'iqama expiry', 'iqama expiry date'],
        'passport.number' => ['رقم الجواز', 'رقم جواز السفر', 'جواز السفر', 'الجواز', 'رقم الباسبور', 'الباسبور', 'passport', 'passport no', 'passport number'],
        'passport.start_date' => ['تاريخ اصدار الجواز', 'تاريخ اصدار جواز السفر', 'passport issue date'],
        'passport.end_date' => ['تاريخ انتهاء الجواز', 'انتهاء الجواز', 'تاريخ انتهاء جواز السفر', 'passport expiry', 'passport expiry date'],
        'border_number.number' => ['رقم الحدود', 'رقم الحدوديه', 'border number', 'border no'],
        'border_number.start_date' => ['تاريخ دخول المملكه', 'تاريخ اصدار رقم الحدود'],
        'border_number.end_date' => ['تاريخ انتهاء رقم الحدود'],
        'work_permit.number' => ['رقم رخصه العمل', 'رخصه العمل', 'رقم تصريح العمل', 'تصريح العمل', 'work permit', 'work permit no', 'work permit number', 'work license'],
        'work_permit.start_date' => ['تاريخ اصدار رخصه العمل', 'work permit issue date'],
        'work_permit.end_date' => ['تاريخ انتهاء رخصه العمل', 'انتهاء رخصه العمل', 'work permit expiry', 'work permit expiry date'],
        'contact.phone' => ['الجوال', 'رقم الجوال', 'الهاتف', 'رقم الهاتف', 'الموبايل', 'رقم الموبايل', 'التليفون', 'رقم التليفون', 'الهاتف المحمول', 'phone', 'mobile', 'mobile no', 'mobile number', 'phone number', 'cell'],
        'contact.other_phone' => ['جوال اخر', 'رقم اخر', 'هاتف اخر', 'موبايل اخر', 'رقم بديل', 'جوال بديل', 'other phone', 'second phone', 'alternative phone'],
        'contact.landline' => ['الهاتف الارضي', 'رقم الارضي', 'الهاتف الثابت', 'landline'],
        'contact.email' => ['البريد', 'البريد الالكتروني', 'الايميل', 'ايميل', 'email', 'e mail', 'mail', 'email address'],
        'address.address' => ['العنوان', 'عنوان السكن', 'محل الاقامه', 'العنوان الوطني', 'address', 'home address'],
        'address.postal_code' => ['الرمز البريدي', 'postal code', 'zip', 'zip code'],
        'social.whatsapp' => ['واتساب', 'واتس اب', 'رقم الواتساب', 'whatsapp'],
        'social.facebook' => ['فيسبوك', 'facebook'],
        'social.telegram' => ['تيليجرام', 'تلجرام', 'telegram'],
        'social.instagram' => ['انستجرام', 'instagram'],
        'social.snapchat' => ['سناب شات', 'snapchat'],
        'social.linkedin' => ['لينكدان', 'لينكد ان', 'linkedin'],
        'about.about' => ['نبذه', 'نبذه مختصره', 'نبذه عن الموظف', 'about', 'about me', 'summary'],
        'contract.contract_number' => ['رقم العقد', 'contract number', 'contract no'],
        'contract.start_date' => ['تاريخ بدايه العقد', 'بدايه العقد', 'تاريخ العقد', 'contract start', 'contract start date', 'contract date'],
        'contract.commencement_date' => ['تاريخ المباشره', 'تاريخ التعيين', 'تاريخ بدايه العمل', 'تاريخ الالتحاق', 'المباشره', 'joining date', 'join date', 'hire date', 'hiring date', 'commencement date'],
        'contract.contract_duration' => ['مده العقد', 'contract duration', 'contract period'],
        'contract.notice_period' => ['فتره الاشعار', 'مده الاشعار', 'فتره الانذار', 'notice period'],
        'contract.probation_period' => ['فتره التجربه', 'مده التجربه', 'probation', 'probation period'],
        'contract.nature_work' => ['طبيعه العمل', 'نوع الدوام', 'work nature', 'employment type'],
        'contract.working_hours' => ['ساعات العمل', 'عدد ساعات العمل', 'ساعات العمل الاسبوعيه', 'working hours', 'weekly hours'],
        'contract.annual_leave' => ['الاجازه السنويه', 'ايام الاجازه السنويه', 'رصيد الاجازه السنويه', 'annual leave', 'annual leave days'],
        'salary.salary' => ['الراتب', 'الراتب الاساسي', 'المرتب', 'المرتب الاساسي', 'الراتب الشهري', 'الاجر الاساسي', 'salary', 'basic salary', 'base salary', 'monthly salary'],
        'salary.salary_period' => ['دوره الراتب', 'دوره الصرف', 'salary period', 'pay period'],
        'bank.bank' => ['البنك', 'اسم البنك', 'bank', 'bank name'],
        'bank.iban' => ['الايبان', 'ايبان', 'رقم الايبان', 'iban', 'iban number', 'iban no'],
        'bank.account_number' => ['رقم الحساب', 'رقم الحساب البنكي', 'الحساب البنكي', 'account number', 'account no', 'bank account'],
        'bank.account_holder' => ['اسم صاحب الحساب', 'صاحب الحساب', 'account holder', 'account name', 'beneficiary name'],
        'bank.swift' => ['سويفت', 'السويفت كود', 'swift', 'swift code', 'bic'],
        'qualification.degree' => ['المؤهل', 'المؤهل العلمي', 'المؤهل الدراسي', 'الدرجه العلميه', 'الشهاده الدراسيه', 'degree', 'qualification', 'education'],
        'qualification.specialization' => ['التخصص', 'التخصص الدراسي', 'specialization', 'major', 'field of study'],
        'qualification.university' => ['الجامعه', 'اسم الجامعه', 'جهه التخرج', 'university'],
        'qualification.grade' => ['المعدل', 'النسبه المئويه', 'معدل التخرج', 'التقدير', 'gpa', 'grade'],
        'qualification.graduation_date' => ['تاريخ التخرج', 'سنه التخرج', 'graduation date', 'graduation year'],
        'experience.job_name' => ['الوظيفه السابقه', 'المسمي الوظيفي السابق', 'previous job', 'previous position'],
        'experience.company_name' => ['الشركه السابقه', 'جهه العمل السابقه', 'previous company', 'previous employer'],
        'experience.from' => ['من تاريخ', 'بدايه الخبره', 'experience from'],
        'experience.to' => ['الي تاريخ', 'نهايه الخبره', 'experience to'],
        'course.name' => ['الدوره', 'اسم الدوره', 'الدوره التدريبيه', 'course', 'course name'],
        'course.institute' => ['المعهد', 'جهه التدريب', 'institute', 'training center'],
        'course.date_obtain' => ['تاريخ الدوره', 'تاريخ الحصول علي الدوره', 'course date'],
        'certificate.name' => ['الشهاده المهنيه', 'اسم الشهاده المهنيه', 'الاعتماد المهني', 'professional certificate'],
        'certificate.number' => ['رقم الاعتماد', 'رقم الشهاده المهنيه', 'certificate number'],
        'certificate.professional_body' => ['الجهه المهنيه', 'جهه الاعتماد', 'professional body'],
        'certificate.date_obtain' => ['تاريخ الحصول علي الشهاده', 'certificate date'],
        'certificate.date_end' => ['تاريخ انتهاء الشهاده', 'certificate expiry'],
        'relative.marital_status' => ['الحاله الاجتماعيه', 'الحاله الزوجيه', 'marital status'],
        'relative.name' => ['اسم القريب', 'شخص للطوارئ', 'جهه اتصال الطوارئ', 'اسم جهه الطوارئ', 'emergency contact', 'emergency contact name', 'relative name'],
        'relative.relationship' => ['صله القرابه', 'صله القريب', 'relationship', 'relation'],
        'relative.phone' => ['جوال القريب', 'رقم القريب', 'رقم الطوارئ', 'جوال الطوارئ', 'emergency phone', 'emergency contact phone', 'emergency number'],
    ];

    /** Nobody means to save these, so there is no need to ask the model about them. */
    private const IGNORED = ['م', 'ت', 'مسلسل', 'الرقم المسلسل', 'رقم مسلسل', 'الترقيم', 'no', 'sn', 's n', 'serial', 'serial no', 'serial number', 'ملاحظات', 'الملاحظات', 'notes', 'remarks', ''];

    /** Where the title alone is not enough for the model. */
    private const HINTS = [
        'personal.sex' => 'ذكر أو أنثى',
        'contract.nature_work' => 'نوع الدوام: كامل أو جزئي، وليس اسم الوظيفة',
        'salary.salary_period' => 'دورة الراتب: شهري أو أسبوعي',
        'qualification.degree' => 'الدرجة فقط، مثل بكالوريوس',
        'qualification.specialization' => 'التخصص، مثل هندسة مدنية',
        'qualification.grade' => 'المعدل كما هو، مثل 3 من 5',
    ];

    /** @var array<string, string>|null title => field */
    private static ?array $known = null;

    /**
     * @param  list<string>  $titles
     * @return array<int, string> position => field. A title that is not known has no entry.
     */
    public static function match(array $titles): array
    {
        $matched = [];
        $document = null;
        foreach ($titles as $at => $title) {
            $plain = self::plain($title);
            $field = self::known()[$plain] ?? null;
            if ($field === null && $document !== null) {
                $field = match (true) {
                    in_array($plain, array_map(self::plain(...), self::START), true) => "{$document}.start_date",
                    in_array($plain, array_map(self::plain(...), self::END), true) => "{$document}.end_date",
                    default => null,
                };
            }
            if ($field !== null && ! in_array($field, $matched, true)) {
                $matched[$at] = $field;
            }
            $section = $field === null ? null : strtok($field, '.');
            $document = in_array($section, self::DOCUMENTS, true) ? $section : ($field === null ? $document : null);
        }

        return $matched;
    }

    public static function isIgnored(string $title): bool
    {
        return in_array(self::plain($title), self::IGNORED, true);
    }

    /** @return list<string> */
    public static function fields(): array
    {
        return array_keys(self::FIELDS);
    }

    /** @return list<string> the fields of one section, for reading a document */
    public static function of(string $section): array
    {
        return collect(self::FIELDS)->keys()
            ->diff([...self::NAME_PARTS])
            ->filter(fn (string $field) => str_starts_with($field, "{$section}."))
            ->map(fn (string $field) => substr($field, strlen($section) + 1))->values()->all();
    }

    /** What to call a field when asking the model about it. */
    public static function describe(string $field): string
    {
        return self::FIELDS[$field][0];
    }

    public static function hint(string $field): string
    {
        return self::HINTS[$field] ?? self::describe($field);
    }

    /** @return array<string, string> */
    private static function known(): array
    {
        return self::$known ??= collect(self::FIELDS)
            ->flatMap(fn (array $titles, string $field) => collect($titles)->mapWithKeys(fn (string $title) => [self::plain($title) => $field]))->all();
    }

    /** "رقم الهوية / الإقامة *" and "رقم هويه الاقامه" are the same title. */
    private static function plain(string $title): string
    {
        $title = preg_replace('/\([^)]*\)|[^\p{L}\p{N}]+/u', ' ', Values::flat(str_replace('_', ' ', $title)));
        $words = preg_split('/\s+/u', trim($title), -1, PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_map(fn (string $word) => mb_strlen($word) > 3 ? preg_replace('/^(ال|لل)/u', '', $word) : $word, $words));
    }
}
