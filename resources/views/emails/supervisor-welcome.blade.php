<!doctype html>
<html lang="en">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Welcome to CivicRide</title>
  </head>
  <body style="margin:0;padding:0;background:#f5f7fb;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f7fb;padding:24px 12px;">
      <tr>
        <td align="center">
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border:1px solid #e5e7eb;border-radius:8px;overflow:hidden;">
            <tr>
              <td style="padding:24px 24px 12px 24px;background:#0f4c81;color:#ffffff;">
                <h1 style="margin:0;font-size:24px;line-height:1.3;">Welcome to CivicRide</h1>
              </td>
            </tr>
            <tr>
              <td style="padding:24px;">
                <p style="margin:0 0 16px 0;font-size:16px;line-height:1.6;">Hello {{ $supervisor->name }},</p>
                <p style="margin:0 0 16px 0;font-size:16px;line-height:1.6;">
                  Your agency <strong>{{ $tenant->name }}</strong> has been created on CivicRide. You are set up as the Supervisor for this agency.
                </p>
                <p style="margin:0 0 16px 0;font-size:16px;line-height:1.6;">
                  You can sign in with your email address (<strong>{{ $supervisor->email }}</strong>) and the password you created during setup.
                </p>
                <p style="margin:0 0 24px 0;">
                  <a href="{{ $loginUrl }}" style="display:inline-block;background:#0f4c81;color:#ffffff;text-decoration:none;padding:12px 20px;border-radius:6px;font-size:16px;font-weight:600;">Sign in to CivicRide</a>
                </p>
                <p style="margin:0 0 8px 0;font-size:14px;line-height:1.6;color:#4b5563;">
                  If the button does not work, copy and paste this link into your browser:
                </p>
                <p style="margin:0;font-size:14px;line-height:1.6;word-break:break-word;">
                  <a href="{{ $loginUrl }}" style="color:#0f4c81;">{{ $loginUrl }}</a>
                </p>
              </td>
            </tr>
            <tr>
              <td style="padding:16px 24px;background:#f9fafb;border-top:1px solid #e5e7eb;font-size:12px;line-height:1.6;color:#6b7280;">
                This message was sent by CivicRide because an agency account was created for this email address.
              </td>
            </tr>
          </table>
        </td>
      </tr>
    </table>
  </body>
</html>
