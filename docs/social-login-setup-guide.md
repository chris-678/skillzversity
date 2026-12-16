# Social login — Chris's console setup (free, ~10 min total)

Do these when ready; paste the keys into wp-admin → Skillzversity LMS → Social Login.

## Google (console.cloud.google.com)
1. Create project "Skillzversity" (or reuse one).
2. APIs & Services → OAuth consent screen: External; app name "Skillzversity"; support email info@skillzversity.com; add your email as developer contact. Save.
3. Credentials → Create credentials → OAuth client ID → Web application. Name: "Skillzversity Web".
4. Authorized redirect URIs (add both):
   - https://staging.skillzversity.com/?sv_social=google
   - https://skillzversity.com/?sv_social=google
5. Create → copy Client ID + Client secret into the Social Login settings.
6. Publish the consent screen (Testing → Publish) so any Google user can sign in. No verification needed for basic profile/email scopes.

## Facebook (developers.facebook.com)
1. My Apps → Create App → type "Consumer" (or "Authenticate and request data from users with Facebook Login"). Name: "Skillzversity".
2. Add product: Facebook Login → Web. Site URL: https://skillzversity.com
3. Facebook Login → Settings → Valid OAuth Redirect URIs (add both):
   - https://staging.skillzversity.com/?sv_social=facebook
   - https://skillzversity.com/?sv_social=facebook
4. Settings → Basic: copy App ID + App Secret into the Social Login settings. Add Privacy Policy URL: https://skillzversity.com/privacy-policy/ (page exists on the new theme; create if missing).
5. Switch app mode Development → Live (top toggle). Basic email/public_profile permissions need no App Review.

## Notes
- Secrets go only into the wp-admin settings fields — never in chat.
- Buttons appear automatically once credentials are saved.
- Admin accounts cannot use social login (password only, by design).
