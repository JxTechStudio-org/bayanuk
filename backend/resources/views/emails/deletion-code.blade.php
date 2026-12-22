<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('messages.deletion_code_subject') }}</title>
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
                <h2 style="font-size: 18px; margin-top: 0; color: #1f2937;">
                    {{ app()->getLocale() === 'ar' ? 'رمز تأكيد حذف الحساب' : 'Account deletion code' }}
                </h2>
                <p style="font-size: 15px; color: #4b5563; line-height: 1.6;">
                    {{ app()->getLocale() === 'ar'
                        ? "أدخل هذا الرمز لتأكيد حذف حسابك وكل مستنداتك. الرمز صالح لمدة {$minutes} دقائق ولمرة واحدة:"
                        : "Enter this code to confirm the deletion of your account and all your documents. It is single-use and expires in {$minutes} minutes:" }}
                </p>
                <div data-code="{{ $code }}" style="text-align: center; margin: 32px 0; font-size: 32px; font-weight: 700; letter-spacing: 8px; color: #111827;" dir="ltr">{{ $code }}</div>
                <p style="font-size: 13px; color: #9ca3af; line-height: 1.5;">
                    {{ app()->getLocale() === 'ar'
                        ? 'إذا لم تطلب حذف حسابك، تجاهل هذا البريد، ولن يُحذف شيء.'
                        : 'If you did not ask to delete your account, ignore this email. Nothing will be deleted.' }}
                </p>
            </td>
        </tr>
    </table>
</body>
</html>
