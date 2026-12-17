# Frugal Domain — تشغيل ربط LinkedIn

يستضيف Laravel واجهة الإدارة على https://api.frugaldomain.site/admin/linkedin ويستخرج عنوان العودة من APP_URL واسم المسار linkedin.callback. ملف .env المحلي يشير إلى عنوان تطوير HTTP، ولذلك يرفض التكامل العمل عليه. استخدم مضيف HTTPS مطابقًا للإعدادات.

## تجهيز الإنتاج

1. انشر ملفات API المعدلة على خادم الموقع مع الاحتفاظ بمفتاح APP_KEY الحالي. احصر الوصول العام بمجلد api/public. امنع تسجيل ترويسة Authorization وأجسام طلبات OAuth وسلسلة الاستعلام لمسار العودة في الوكيل والسجلات وأدوات التتبع. احمِ ملف إعدادات Laravel المجمعة لأنه يحتوي على الأسرار.
2. في LinkedIn Developer Portal اطلب Community Management API. ضمن Auth أضف العنوان التالي إلى Authorized redirect URLs من دون شرطة أخيرة.

    https://api.frugaldomain.site/api/integrations/linkedin/callback

3. اضبط APP_URL=https://api.frugaldomain.site وAPP_DEBUG=false وSESSION_SECURE_COOKIE=true وSESSION_SAME_SITE=lax وCACHE_STORE=database. استخدم مخزن أسرار الخادم لحقن LINKEDIN_CLIENT_SECRET وأضف LINKEDIN_CLIENT_ID ورقم الشركة LINKEDIN_ORGANIZATION_ID واسمها المطابق LINKEDIN_ORGANIZATION_NAME وإصدار LinkedIn المدعوم LINKEDIN_VERSION بصيغة YYYYMM. بعد التأكد يدويًا من الصلاحيات المفعلة في Auth اضبط LINKEDIN_APPROVED_SCOPES=r_organization_admin,w_organization_social. يتحقق الخادم من الصلاحيات الفعلية بعد التفويض. لا تمنح إعدادات الخادم وحدها موافقة LinkedIn.
4. شغّل من مجلد api على الخادم القائم

```sh
php artisan migrate --path=app/Modules/Marketing/database/migrations/2026_12_17_000001_create_linkedin_connections.php --force
php artisan config:cache
php artisan route:cache
php artisan route:list --path=linkedin
```

5. افحص صفحة الإدارة عبر HTTPS. طلب العودة المباشر دون جلسة ينبغي أن يرجع 403. ادخل بحساب admin أو super-admin ثم ابدأ الربط من الصفحة في المتصفح ذاته خلال عشر دقائق. يجب أن يكون العضو ADMINISTRATOR معتمدًا للصفحة. عند انتهاء الرمز أعد الربط. الفصل يحذف الرمز المحلي، ولإلغاء التفويض لدى LinkedIn احذف التطبيق من إعدادات الحساب أيضًا.

## Windows Worker

لم يُعثر على مصدر عامل التسويق في المشروع. يدعم الخادم مفتاح جهاز واحد. لتوليد مفتاح وحفظه مشفرًا بحساب Windows المشغّل للعامل نفّذ PowerShell مرة واحدة في ذلك الحساب. الناتج الظاهر هو البصمة فقط. احتفظ بالملف في مجلد المستخدم الخاص.

```powershell
$bytes = New-Object byte[] 32
[Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
$key = [Convert]::ToBase64String($bytes)
ConvertTo-SecureString $key -AsPlainText -Force | ConvertFrom-SecureString | Set-Content "$env:LOCALAPPDATA\frugal-linkedin.key"
$hash = [Security.Cryptography.SHA256]::Create().ComputeHash([Text.Encoding]::UTF8.GetBytes($key))
[BitConverter]::ToString($hash).Replace('-','').ToLowerInvariant()
Remove-Variable key,bytes
```

ضع البصمة في LINKEDIN_DEVICE_SHA256. اضبط LINKEDIN_DEVICE_ABILITIES=read,verify وأضف ,publish فقط عند السماح بالنشر أو ,disconnect للسماح بالفصل. امسح البصمة أو بدّلها لإلغاء الوصول. أعد تشغيل php artisan config:cache بعد كل تغيير.

```powershell
$secret = Get-Content "$env:LOCALAPPDATA\frugal-linkedin.key" | ConvertTo-SecureString
$credential = [PSCredential]::new('worker',$secret)
$headers = @{Authorization="Bearer " + $credential.GetNetworkCredential().Password; Accept="application/json"}
$base = 'https://api.frugaldomain.site/api/integrations/linkedin'
Invoke-RestMethod "$base/status" -Headers $headers -MaximumRedirection 0
Invoke-RestMethod "$base/organization" -Headers $headers -MaximumRedirection 0
Invoke-RestMethod "$base/verify" -Headers $headers -Method Post -MaximumRedirection 0
Remove-Variable headers,credential,secret
```

استخدم عنوان العودة ذاته إذا طلبه برنامج Windows. التفويض يتم في متصفح المدير فقط. طلب POST /publish يقبل JSON بحقل text ونص عام حتى 3000 حرف وحقل request_id من نوع UUID ثابت للعملية لمنع إعادة الطلب لمدة يوم في ذاكرة التخزين المشتركة. لا تعاود النشر تلقائيًا عند انقطاع الاتصال. تحقق من الصفحة أولًا. POST /disconnect يحذف الربط. اختبارات php vendor/bin/pest tests/Feature/LinkedInTest.php تستخدم SQLite في الذاكرة وطلبات وهمية فقط.
