<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $subjectLine }}</title>
</head>
<body style="margin:0;padding:0;background-color:#F7F5F0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1A1A1A;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#F7F5F0;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" style="max-width:600px;width:100%;background-color:#FFFFFF;border-radius:12px;overflow:hidden;">
                    <!-- Header -->
                    <tr>
                        <td style="padding:32px 36px 12px 36px;">
                            <div style="font-size:26px;font-weight:800;letter-spacing:-0.5px;color:#C87D20;">
                                UrbanX
                            </div>
                        </td>
                    </tr>

                    <!-- Headline & Intro -->
                    <tr>
                        <td style="padding:8px 36px 20px 36px;">
                            <h1 style="margin:0 0 12px 0;font-size:28px;line-height:1.25;font-weight:800;color:#1A1A1A;">
                                {{ $headline }}
                            </h1>
                            <p style="margin:0;font-size:15px;line-height:1.6;color:#4A4A4A;">
                                {{ $intro }}
                            </p>
                        </td>
                    </tr>

                    <!-- Celebration GIF Banner -->
                    <tr>
                        <td style="padding:4px 36px 24px 36px;" align="center">
                            @php
                                $gifPath = public_path('images/emails/celebration.gif');
                                $gifSrc = (isset($message) && is_file($gifPath))
                                    ? $message->embed($gifPath)
                                    : $gifUrl;
                            @endphp
                            <img src="{{ $gifSrc }}"
                                 alt="Celebration"
                                 width="528"
                                 style="display:block;width:100%;max-width:528px;height:auto;border-radius:10px;border:0;">
                        </td>
                    </tr>

                    <!-- Platform Tips & CTA -->
                    <tr>
                        <td style="padding:4px 36px 24px 36px;">
                            <h2 style="margin:0 0 10px 0;font-size:18px;font-weight:700;color:#1A1A1A;">
                                {{ $sectionTitle }}
                            </h2>
                            @if(!empty($sectionLead))
                                <p style="margin:0 0 10px 0;font-size:14px;line-height:1.6;color:#4A4A4A;">
                                    {{ $sectionLead }}
                                </p>
                            @endif
                            <ul style="margin:0 0 22px 0;padding-left:20px;font-size:14px;line-height:1.7;color:#4A4A4A;">
                                @foreach($bullets as $bullet)
                                    <li style="margin-bottom:4px;">{{ $bullet }}</li>
                                @endforeach
                            </ul>

                            <table role="presentation" cellspacing="0" cellpadding="0" border="0">
                                <tr>
                                    <td style="border-radius:8px;background-color:#C87D20;">
                                        <a href="{{ $ctaUrl }}"
                                           style="display:inline-block;padding:12px 24px;font-size:14px;font-weight:700;color:#FFFFFF;text-decoration:none;border-radius:8px;">
                                            {{ $ctaLabel }}
                                        </a>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    @if(!empty($nextStepsText))
                    <!-- What happens next -->
                    <tr>
                        <td style="padding:4px 36px 20px 36px;">
                            <h2 style="margin:0 0 8px 0;font-size:18px;font-weight:700;color:#1A1A1A;">
                                What happens next?
                            </h2>
                            <p style="margin:0;font-size:14px;line-height:1.6;color:#4A4A4A;">
                                {{ $nextStepsText }}
                            </p>
                        </td>
                    </tr>
                    @endif

                    <!-- Have a question -->
                    <tr>
                        <td style="padding:4px 36px 28px 36px;">
                            <h2 style="margin:0 0 8px 0;font-size:18px;font-weight:700;color:#1A1A1A;">
                                Have a question?
                            </h2>
                            <p style="margin:0;font-size:14px;line-height:1.6;color:#4A4A4A;">
                                If you need any help, contact Support in the UrbanX app or reply to this email.
                            </p>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td style="padding:20px 36px 28px 36px;border-top:1px solid #EFECE6;">
                            <div style="font-size:18px;font-weight:800;color:#C87D20;margin-bottom:6px;">
                                UrbanX
                            </div>
                            <p style="margin:0 0 4px 0;font-size:12px;color:#7A7A7A;">
                                Moving your city forward
                            </p>
                            <p style="margin:0;font-size:12px;color:#9A9A9A;">
                                &copy; {{ date('Y') }} UrbanX. All rights reserved.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
