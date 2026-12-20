<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CampaignClick;
use App\Models\CampaignLead;
use App\Models\CampaignLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CampaignTrackingController extends Controller
{
    public function offer(Request $request): JsonResponse
    {
        $ref = $this->cleanParam($request->query('ref') ?? $request->query('ref_code'), 100);
        $link = $ref ? CampaignLink::where('ref_code', $ref)->first() : null;

        return response()->json([
            'status' => true,
            'data' => [
                'ref_code' => $ref,
                'label' => $link?->label,
                'source' => $link?->source,
                'campaign' => $link?->campaign ?? '6months_free',
                'trial_months' => (int) ($link?->trial_months ?? 6),
                'registered_link' => (bool) $link,
            ],
        ]);
    }

    public function trackClick(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ref' => ['nullable', 'string', 'max:100'],
            'ref_code' => ['nullable', 'string', 'max:100'],
            'utm_source' => ['nullable', 'string', 'max:100'],
            'source' => ['nullable', 'string', 'max:100'],
            'utm_campaign' => ['nullable', 'string', 'max:100'],
            'campaign' => ['nullable', 'string', 'max:100'],
            'landing_url' => ['nullable', 'string', 'max:500'],
            'referer' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid tracking parameters.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $refCode = $this->cleanParam($request->input('ref_code') ?? $request->input('ref'), 100);
        $source = $this->cleanParam($request->input('source') ?? $request->input('utm_source'), 100);
        $campaign = $this->cleanParam($request->input('campaign') ?? $request->input('utm_campaign'), 100);
        $landingUrl = $this->cleanParam($request->input('landing_url'), 500);
        $referer = $this->cleanParam($request->input('referer') ?? $request->header('Referer'), 500);

        if ($refCode === null && $source === null && $campaign === null) {
            $path = $landingUrl ? (parse_url($landingUrl, PHP_URL_PATH) ?? '') : '';
            if (in_array(rtrim($path, '/'), ['/s', '/s.html'], true) || $path === '/s/') {
                $source = 'direct';
                $campaign = '6months_free';
            }
        }

        $click = CampaignClick::create([
            'ref_code' => $refCode,
            'source' => $source,
            'campaign' => $campaign,
            'user_agent' => Str::limit((string) $request->userAgent(), 1000, ''),
            'ip_address' => $request->ip(),
            'landing_url' => $landingUrl,
            'referer' => $referer,
        ]);

        return response()->json([
            'status' => true,
            'click_id' => $click->id,
        ], 201);
    }

    public function storeLead(Request $request): JsonResponse
    {
        $isAr = strtolower((string) $request->header('Accept-Language', 'ar')) !== 'en';
        if ($request->filled('lang')) {
            $isAr = strtolower((string) $request->input('lang')) === 'ar';
        }

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'phone' => ['required', 'string', 'min:7', 'max:30'],
            'academy_name' => ['required', 'string', 'min:2', 'max:150'],
            'players_count' => ['required', 'integer', 'min:1', 'max:100000'],
            'ref' => ['nullable', 'string', 'max:100'],
            'ref_code' => ['nullable', 'string', 'max:100'],
            'referral_code' => ['nullable', 'string', 'max:100'],
            'utm_source' => ['nullable', 'string', 'max:100'],
            'source' => ['nullable', 'string', 'max:100'],
            'signup_source' => ['nullable', 'string', 'max:100'],
            'utm_campaign' => ['nullable', 'string', 'max:100'],
            'campaign' => ['nullable', 'string', 'max:100'],
            'signup_campaign' => ['nullable', 'string', 'max:100'],
        ], $isAr ? [
            'name.required' => 'الاسم مطلوب.',
            'name.min' => 'يرجى إدخال اسم صحيح (حرفين على الأقل).',
            'phone.required' => 'رقم الهاتف مطلوب.',
            'phone.min' => 'رقم الهاتف غير مكتمل.',
            'academy_name.required' => 'اسم الأكاديمية أو الفريق مطلوب.',
            'academy_name.min' => 'يرجى إدخال اسم الأكاديمية أو الفريق.',
            'players_count.required' => 'عدد اللاعبين مطلوب.',
            'players_count.integer' => 'يرجى إدخال رقم صحيح لعدد اللاعبين.',
            'players_count.min' => 'عدد اللاعبين يجب أن يكون 1 على الأقل.',
        ] : []);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $isAr ? 'يرجى إدخال الاسم ورقم الهاتف بشكل صحيح.' : 'Please enter a valid name and phone number.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $name = trim((string) $request->input('name'));
        $phone = preg_replace('/[^\d+]/', '', trim((string) $request->input('phone')));
        if (strlen(preg_replace('/\D/', '', $phone)) < 7) {
            return response()->json([
                'status' => false,
                'message' => $isAr ? 'يرجى إدخال رقم هاتف صحيح.' : 'Please enter a valid phone number.',
                'errors' => [
                    'phone' => [$isAr ? 'يرجى إدخال رقم هاتف صحيح.' : 'Please enter a valid phone number.'],
                ],
            ], 422);
        }

        $refCode = $this->cleanParam(
            $request->input('ref_code') ?? $request->input('referral_code') ?? $request->input('ref'),
            100
        );
        $source = $this->cleanParam(
            $request->input('source') ?? $request->input('signup_source') ?? $request->input('utm_source'),
            100
        ) ?? 'sms';
        $campaign = $this->cleanParam(
            $request->input('campaign') ?? $request->input('signup_campaign') ?? $request->input('utm_campaign'),
            100
        ) ?? '6months_free';

        $link = $refCode ? CampaignLink::where('ref_code', $refCode)->first() : null;
        $trialMonths = (int) ($link?->trial_months ?? 6);

        $lead = CampaignLead::create([
            'ref_code' => $refCode,
            'name' => $name,
            'phone' => $phone,
            'academy_name' => trim((string) $request->input('academy_name')),
            'players_count' => (int) $request->input('players_count'),
            'source' => $link?->source ?: $source,
            'campaign' => $link?->campaign ?: $campaign,
            'trial_months' => $trialMonths,
            'status' => 'new',
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 1000, ''),
        ]);

        return response()->json([
            'status' => true,
            'message' => $isAr
                ? "تم تسجيل طلبك للحصول على {$trialMonths} شهور مجانية بنجاح! جاري تحويلك للموقع..."
                : "Your request for {$trialMonths} free months has been saved! Redirecting...",
            'data' => [
                'lead_id' => $lead->id,
                'ref_code' => $lead->ref_code,
                'name' => $lead->name,
                'phone' => $lead->phone,
                'academy_name' => $lead->academy_name,
                'players_count' => $lead->players_count,
                'trial_months' => $lead->trial_months,
                'redirect_url' => 'https://hagzz.el7lm.com/',
            ],
        ], 201);
    }

    public function register(Request $request): JsonResponse
    {
        $isAr = strtolower((string) $request->header('Accept-Language', 'ar')) !== 'en';
        if ($request->filled('lang')) {
            $isAr = strtolower((string) $request->input('lang')) === 'ar';
        }

        $validator = Validator::make($request->all(), [
            'academy_name' => ['required', 'string', 'min:2', 'max:100'],
            'contact_name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'phone' => ['required', 'string', 'min:7', 'max:25'],
            'password' => ['required', 'string', 'min:6', 'max:100'],
            'country_iso2' => ['nullable', 'string', 'size:2'],
            'business_type' => ['nullable', 'in:academy,venue,hybrid,gym,health_center'],
            'referral_code' => ['nullable', 'string', 'max:100'],
            'ref' => ['nullable', 'string', 'max:100'],
            'ref_code' => ['nullable', 'string', 'max:100'],
            'signup_source' => ['nullable', 'string', 'max:100'],
            'source' => ['nullable', 'string', 'max:100'],
            'utm_source' => ['nullable', 'string', 'max:100'],
            'signup_campaign' => ['nullable', 'string', 'max:100'],
            'campaign' => ['nullable', 'string', 'max:100'],
            'utm_campaign' => ['nullable', 'string', 'max:100'],
        ], $isAr ? [
            'academy_name.required' => 'اسم الأكاديمية أو النادي مطلوب.',
            'academy_name.min' => 'يجب أن يكون اسم الأكاديمية حرفين على الأقل.',
            'academy_name.max' => 'اسم الأكاديمية يجب ألا يتجاوز 100 حرف.',
            'contact_name.required' => 'الاسم الكامل مطلوب.',
            'contact_name.min' => 'يجب أن يكون الاسم حرفين على الأقل.',
            'email.required' => 'البريد الإلكتروني مطلوب.',
            'email.email' => 'يرجى إدخال بريد إلكتروني صحيح.',
            'phone.required' => 'رقم الجوال / الواتساب مطلوب.',
            'phone.min' => 'رقم الجوال غير مكتمل.',
            'password.required' => 'كلمة المرور مطلوبة.',
            'password.min' => 'كلمة المرور يجب أن تكون 6 أحرف على الأقل.',
        ] : []);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $isAr ? 'يرجى التحقق من البيانات المدخلة.' : 'Please check the submitted fields.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $email = strtolower(trim((string) $request->input('email')));
        $phone = preg_replace('/[^\d+]/', '', trim((string) $request->input('phone')));
        if (strlen(preg_replace('/\D/', '', $phone)) < 7) {
            return response()->json([
                'status' => false,
                'message' => $isAr ? 'رقم الجوال غير صالح.' : 'Invalid phone number.',
                'errors' => [
                    'phone' => [$isAr ? 'يرجى إدخال رقم جوال صحيح.' : 'Please enter a valid phone number.'],
                ],
            ], 422);
        }

        $emailExists = DB::table('academies')->where('email', $email)->exists()
            || (Schema::hasTable('partner_users') && DB::table('partner_users')->where('email', $email)->exists());
        if ($emailExists) {
            return response()->json([
                'status' => false,
                'message' => $isAr ? 'البريد الإلكتروني مسجل بالفعل.' : 'Email is already registered.',
                'errors' => [
                    'email' => [$isAr ? 'هذا البريد الإلكتروني مسجل بالفعل، يمكنك تسجيل الدخول من بوابة الشركاء.' : 'This email is already registered. Please sign in to the partner portal.'],
                ],
            ], 422);
        }

        $phoneExists = DB::table('academies')->where('phone', $phone)->exists();
        if ($phoneExists) {
            return response()->json([
                'status' => false,
                'message' => $isAr ? 'رقم الجوال مسجل بالفعل.' : 'Phone number is already registered.',
                'errors' => [
                    'phone' => [$isAr ? 'رقم الجوال مسجل بالفعل لحساب آخر.' : 'This phone number is already registered to another account.'],
                ],
            ], 422);
        }

        $academyName = trim((string) $request->input('academy_name'));
        $contactName = trim((string) $request->input('contact_name'));
        $businessType = $request->input('business_type') ?: 'academy';
        $countryIso2 = strtoupper(trim((string) ($request->input('country_iso2') ?: 'QA')));

        $refCode = $this->cleanParam(
            $request->input('referral_code') ?? $request->input('ref_code') ?? $request->input('ref'),
            100
        );
        $source = $this->cleanParam(
            $request->input('signup_source') ?? $request->input('source') ?? $request->input('utm_source'),
            100
        ) ?? ($refCode ? 'direct' : 'organic');
        $campaign = $this->cleanParam(
            $request->input('signup_campaign') ?? $request->input('campaign') ?? $request->input('utm_campaign'),
            100
        ) ?? '6months_free';

        $link = $refCode ? CampaignLink::where('ref_code', $refCode)->first() : null;
        $trialMonths = (int) ($link?->trial_months ?? 6);
        $startsAt = now()->toDateString();
        $trialEndsAt = now()->addMonthsNoOverflow($trialMonths)->toDateString();
        $billingStartsAt = now()->addMonthsNoOverflow($trialMonths)->addDay()->toDateString();

        $nameParts = preg_split('/\s+/', $contactName, 2);
        $firstName = $nameParts[0] ?? $contactName;
        $lastName = $nameParts[1] ?? '';
        $hashedPassword = Hash::make((string) $request->input('password'));

        $academyId = DB::transaction(function () use (
            $academyName,
            $contactName,
            $firstName,
            $lastName,
            $email,
            $phone,
            $hashedPassword,
            $businessType,
            $countryIso2,
            $refCode,
            $source,
            $campaign,
            $trialMonths,
            $startsAt,
            $trialEndsAt,
            $billingStartsAt
        ) {
            $country = DB::table('countries')->where('iso2', $countryIso2)->first()
                ?? DB::table('countries')->where('iso2', 'QA')->first()
                ?? DB::table('countries')->orderBy('id')->first();

            $nameJson = json_encode(['ar' => $academyName, 'en' => $academyName], JSON_UNESCAPED_UNICODE);
            $now = now();

            $academyData = [
                'email' => $email,
                'phone' => $phone,
                'password' => $hashedPassword,
                'status' => 'active',
                'role' => 'owner',
                'business_type' => $businessType,
                'commercial_name' => $nameJson,
                'app_name' => $nameJson,
                'name' => $contactName,
                'owner_name' => $contactName,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'country_id' => $country?->id,
                'contract_number' => 'CAMP-' . strtoupper(Str::random(8)),
                'account_manager' => $refCode ? ('Campaign: ' . $refCode) : 'Campaign Self-Signup',
                'is_registered' => 1,
                'non_refund_days_count' => 2,
                'settlement_days_count' => 7,
                'bank_account_type' => 'bank_personal',
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (Schema::hasColumn('academies', 'referral_code')) {
                $academyData['referral_code'] = $refCode;
            }
            if (Schema::hasColumn('academies', 'signup_source')) {
                $academyData['signup_source'] = $source;
            }
            if (Schema::hasColumn('academies', 'signup_campaign')) {
                $academyData['signup_campaign'] = $campaign;
            }
            if (Schema::hasColumn('academies', 'trial_months')) {
                $academyData['trial_months'] = $trialMonths;
            }
            if (Schema::hasColumn('academies', 'trial_ends_at')) {
                $academyData['trial_ends_at'] = $trialEndsAt;
            }

            $academyId = DB::table('academies')->insertGetId($academyData);

            if (Schema::hasTable('partner_users')) {
                $partnerUserData = [
                    'academy_id' => $academyId,
                    'name' => $contactName,
                    'email' => $email,
                    'phone' => $phone,
                    'password' => $hashedPassword,
                    'is_owner' => 1,
                    'access_all_branches' => 1,
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (Schema::hasColumn('partner_users', 'access_all_sports')) {
                    $partnerUserData['access_all_sports'] = 1;
                }

                $partnerUserId = DB::table('partner_users')->insertGetId($partnerUserData);

                if (Schema::hasTable('partner_roles') && Schema::hasTable('partner_user_roles')) {
                    $ownerRole = DB::table('partner_roles')
                        ->where('name', 'owner')
                        ->whereNull('academy_id')
                        ->first();
                    if ($ownerRole) {
                        DB::table('partner_user_roles')->insertOrIgnore([
                            'user_id' => $partnerUserId,
                            'role_id' => $ownerRole->id,
                        ]);
                    }
                }
            }

            if (Schema::hasTable('tenant_subscriptions')) {
                $plan = Schema::hasTable('saas_plans')
                    ? (DB::table('saas_plans')->where('code', 'starter')->where('active', 1)->first()
                        ?? DB::table('saas_plans')->where('active', 1)->orderBy('id')->first())
                    : null;

                $marketPrice = ($plan && $country && Schema::hasTable('saas_plan_prices'))
                    ? DB::table('saas_plan_prices')
                        ->where('saas_plan_id', $plan->id)
                        ->where('country_id', $country->id)
                        ->where('active', 1)
                        ->first()
                    : null;

                $priceAmount = (float) ($marketPrice?->monthly_price ?? $plan?->monthly_price ?? 0);

                DB::table('tenant_subscriptions')->insert([
                    'academy_id' => $academyId,
                    'saas_plan_id' => $plan?->id,
                    'saas_plan_price_id' => $marketPrice?->id,
                    'billing_cycle' => 'monthly',
                    'status' => 'trial',
                    'price_amount' => $priceAmount,
                    'list_price_amount' => $priceAmount,
                    'currency_code' => $marketPrice?->currency_code ?? $country?->currency_code ?? 'QAR',
                    'tax_rate' => (float) ($marketPrice?->tax_rate ?? 0),
                    'tax_included' => (bool) ($marketPrice?->tax_included ?? false),
                    'offer_name' => $trialMonths . ' Months Free Campaign',
                    'free_months' => $trialMonths,
                    'discount_value' => 0,
                    'starts_at' => $startsAt,
                    'trial_ends_at' => $trialEndsAt,
                    'billing_starts_at' => $billingStartsAt,
                    'next_billing_at' => $billingStartsAt,
                    'grace_days' => 7,
                    'billing_notes' => 'Campaign: ' . $campaign . ' | Ref: ' . ($refCode ?? 'none') . ' | Source: ' . $source,
                    'auto_renew' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            return $academyId;
        });

        return response()->json([
            'status' => true,
            'message' => $isAr
                ? "تم إنشاء حسابك وتفعيل {$trialMonths} شهور مجانية بنجاح."
                : "Account created and {$trialMonths} free months activated successfully.",
            'data' => [
                'academy_id' => $academyId,
                'email' => $email,
                'referral_code' => $refCode,
                'signup_source' => $source,
                'signup_campaign' => $campaign,
                'trial_months' => $trialMonths,
                'trial_ends_at' => $trialEndsAt,
                'partner_login_url' => 'https://partner.hagzz.el7lm.com/partner/login',
            ],
        ], 201);
    }

    private function cleanParam(mixed $value, int $maxLen): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        return Str::limit($trimmed, $maxLen, '');
    }
}
