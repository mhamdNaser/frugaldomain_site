<!doctype html>
<html lang="ar" dir="rtl">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Frugal Domain · LinkedIn</title>
<style>
body{background:#eef4fa;color:#142944;font:17px/1.8 system-ui;margin:5vh auto;padding:1rem;max-width:750px}
main{background:white;border-radius:20px;padding:5%;box-shadow:0 8px 32px #12284410}
button,a,input,code{display:inline-block;padding:.6rem 1rem;border-radius:8px;font-size:1rem;margin:.3rem;border:1px solid #ccd9e6}
button,a{background:#075ea8;color:white;text-decoration:none;cursor:pointer}code,input{direction:ltr;max-width:90%;overflow-wrap:anywhere}form{display:inline}strong{color:#984314}
</style>
<main>
<h1>Frugal Domain · LinkedIn</h1>
@if($login)
<form method="post" action="/admin/linkedin/login">@csrf
<label>بريد المدير <input type="email" name="email" required></label><br>
<label>كلمة المرور <input type="password" name="password" required></label><br>
<button>دخول لإعدادات الربط</button>
</form>
@else
<p>الحالة <b>{{ $connection['status'] }}</b> · {{ $connection['organization_name'] ?? '' }} {{ $connection['organization_id'] ?? '' }}</p>
<h2>رابط إعادة التوجيه</h2>
<code id="uri">{{ $callback }}</code>
<button onclick="navigator.clipboard.writeText(document.getElementById('uri').textContent).then(()=>this.textContent='تم النسخ')">نسخ</button>
<ol>
<li>في LinkedIn Developer Portal افتح تطبيق الشركة واطلب Community Management API من Products.</li>
<li>ضمن Auth أضف الرابط أعلاه كما هو إلى Authorized redirect URLs.</li>
<li>تأكد من ظهور الصلاحيات التالية ثم أضفها في إعدادات الخادم مع بيانات التطبيق ورقم الصفحة وإصدار API.</li>
</ol>
<code>{{ $scopes }}</code>
<p>عنوان التفويض الأساسي</p><code>{{ $authorization }}</code>
<p>يتولّد رابط التفويض الكامل عند بدء الربط ويُستخدم مرة واحدة.</p>
@if($issue)
<strong>{{ $issue }} · راجع الموافقة وإعدادات الخادم قبل الربط.</strong>
@else
<a href="{{ route('linkedin.connect') }}">ربط صفحة الشركة</a>
@endif
@if($connection['status'] !== 'disconnected')
<form method="post" action="/admin/linkedin/verify">@csrf<button>تحقق</button></form>
<form method="post" action="/admin/linkedin/disconnect" onsubmit="return confirm('حذف الربط من الخادم؟')">@csrf<button>فصل الصفحة</button></form>
@endif
@endif
</main>
</html>
