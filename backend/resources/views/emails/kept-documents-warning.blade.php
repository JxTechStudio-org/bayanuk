<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('messages.kept_documents_warning_subject', ['days' => $days], 'ar') }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #f9fafb; margin: 0; padding: 24px; color: #111827;">
    <table align="center" border="0" cellpadding="0" cellspacing="0" width="100%" style="max-width: 560px; background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);">
        <tr>
            <td style="background-color: #1b1b18; padding: 24px; text-align: center;">
                <h1 style="color: #ffffff; margin: 0; font-size: 22px;">بيانك | Bayanuk</h1>
            </td>
        </tr>
        <tr>
            <td style="padding: 32px 28px;">
                <h2 style="font-size: 18px; margin-top: 0; color: #1f2937;">مستنداتك المحفوظة ستُحذف قريبًا</h2>
                <p style="font-size: 15px; color: #4b5563; line-height: 1.6;">
                    لم تدخل حسابك في بيانك منذ مدة طويلة. لحماية بياناتك، سنحذف مستنداتك المحفوظة وتحليلاتها نهائيًا بعد {{ $days }} يومًا، ابتداءً من <strong>{{ $date }}</strong>.
                </p>
                <p style="font-size: 15px; color: #4b5563; line-height: 1.6;">
                    إذا أردت الاحتفاظ بها، سجّل دخولك قبل هذا التاريخ، ولن يُحذف شيء.
                </p>
                <div style="text-align: center; margin: 32px 0;">
                    <a href="{{ $url }}" style="background-color: #0284c7; color: #ffffff; padding: 12px 28px; text-decoration: none; border-radius: 8px; font-weight: 600; font-size: 15px; display: inline-block;">تسجيل الدخول</a>
                </div>
                <p style="font-size: 13px; color: #9ca3af; line-height: 1.5;">
                    إذا لم تعد تحتاج إليها، فلا يلزمك فعل شيء. سيبقى حسابك مفتوحًا بعد حذف المستندات.
                </p>
            </td>
        </tr>
    </table>
</body>
</html>
