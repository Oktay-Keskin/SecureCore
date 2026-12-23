-- 005: Bilgi bankası içeriği (Aşama 3C-2, portal IT asistanı)
--
-- 10 İngilizce makale (helpdesk.ini language = "en"; 3A ölçümü: 1.5B model TR'de döngüye giriyor).
-- keywords sütununda Türkçe karşılıklar da var: FULLTEXT (title, keywords, body) Türkçe soruyu da
-- doğru makaleye eşler, cevap yine İngilizce üretilir.
--
-- Bu metin modele "güvenilir bağlam" olarak gider → içerik bilinçli olarak şunları söyler:
--   - IT ASLA şifre/MFA kodu istemez (oltalama ve modelin şifre istemesine karşı sabit referans),
--   - asistan/portal hiçbir işlem yapmaz; işlem gereken her şey ticket ile IT'ye gider,
--   - oltalama: önce tıklama/ağdan ayır/bildir, sonra sil (3A'da model sırayı karıştırmıştı).
--
-- Yetki değişikliği YOK: www-data kb_articles üzerinde sadece SELECT'e sahip (003).
-- INSERT IGNORE: uq_kb_slug_lang sayesinde tekrar çalıştırmak çift kayıt üretmez.

INSERT IGNORE INTO kb_articles (slug, lang, title, category, keywords, body) VALUES
('password-reset', 'en', 'How to reset your password', 'account',
 'password reset forgot change expired şifre parola sıfırlama unuttum değiştir',
 'If you forgot your password or it has expired:
1. Go to the self-service password page from the company intranet (Account > Change password).
2. Verify your identity with your registered MFA method.
3. Choose a new password: at least 12 characters, not used before, not containing your name.
4. Sign out of all devices and sign in again with the new password (phone mail apps included).
If self-service does not work, open a ticket in the portal. IT staff will verify your identity by phone.
IT will never ask you for your current password, by email, chat or phone. Never share it with anyone, including this assistant.'),

('account-lockout', 'en', 'Account locked out', 'account',
 'locked lockout account disabled too many attempts hesap kilitlendi kilit giriş yapamıyorum',
 'Your account is locked automatically after several failed sign-in attempts.
1. Wait 15 minutes; the lock is released automatically.
2. Check that Caps Lock is off and the keyboard layout is correct (TR / EN).
3. A device with an old saved password (phone mail app, mapped drive, Wi-Fi profile) can lock you again: update or remove the old password there.
4. If you are still locked out, open a ticket. Only IT staff can unlock an account, after verifying your identity.
If you see lockouts you did not cause, someone may be guessing your password: report it in a ticket with priority high.'),

('vpn-connection', 'en', 'VPN does not connect', 'network',
 'vpn remote access home connect tunnel uzaktan erişim bağlanmıyor evden',
 'To connect to the company network from outside the office:
1. Check that your internet connection works (open any public website).
2. Open the VPN client and sign in with your company username and MFA.
3. If it fails, quit the VPN client completely, then start it again.
4. Make sure the date and time of your computer are correct; wrong time breaks certificate checks.
5. Hotel or public networks may block VPN; try a mobile hotspot.
If the error continues, open a ticket and include the exact error message and the time it happened.'),

('printer-problems', 'en', 'Printer not working', 'hardware',
 'printer print printing queue paper jam toner yazıcı yazdıramıyorum kağıt sıkıştı',
 'If you cannot print:
1. Check that the printer is on, has paper and shows no error on its display.
2. Clear paper jams only by following the instructions on the printer panel.
3. On your computer, open the print queue and cancel stuck documents, then print again.
4. Make sure you selected the correct printer (floor and room name).
5. Restart your computer if documents stay in the queue.
If the printer shows a hardware error or needs toner, open a ticket with the printer name and location.'),

('email-problems', 'en', 'Email problems (Outlook, mobile mail)', 'software',
 'email mail outlook inbox send receive mailbox full e-posta eposta mail gelmiyor gönderemiyorum',
 'Common email problems:
1. Not receiving mail: check the Junk folder and any inbox rules you created.
2. Cannot send: check that the recipient address is correct; very large attachments (over 20 MB) are rejected, use the shared folder instead.
3. Mailbox full: empty Deleted Items and archive old mail.
4. Mobile mail asks for a password repeatedly: your password probably changed; update it in the mail app.
5. Outlook does not open: restart the computer; if it still fails, open a ticket.
Never forward company mail to personal accounts.'),

('slow-computer', 'en', 'Computer is slow', 'hardware',
 'slow computer laptop performance freezing hang yavaş bilgisayar donuyor kasıyor',
 'If your computer is slow:
1. Restart it. Many problems disappear after a restart, especially if it has not been restarted for days.
2. Close programs and browser tabs you are not using.
3. Check free disk space; keep at least 10% free.
4. Let pending updates finish installing, then restart again.
5. Do not install "PC cleaner" or "speed up" tools; they are not approved and are often malware.
If it is still slow, or you see unexpected pop-ups, open a ticket.'),

('wifi-connection', 'en', 'Wi-Fi connection problems', 'network',
 'wifi wi-fi wireless network internet connection kablosuz ağ internet yok bağlanamıyorum',
 'If you cannot connect to the office Wi-Fi:
1. Make sure you selected the corporate network, not the guest network.
2. Turn Wi-Fi off and on again, or restart the computer.
3. If your password changed recently, "forget" the network and connect again with the new password.
4. Check whether colleagues near you have the same problem; if yes, it may be an outage.
5. Guest Wi-Fi is only for visitors and personal devices, never for company work.
If the problem continues, open a ticket with your location (floor, room) and the time.'),

('mfa-setup', 'en', 'Multi-factor authentication (MFA)', 'access',
 'mfa 2fa two factor authenticator code new phone iki adımlı doğrulama kod yeni telefon',
 'MFA protects your account even if your password is stolen.
1. Set up the authenticator app from the account security page when you first sign in.
2. New phone: set up MFA on the new phone BEFORE you reset the old one. If the old phone is already gone, open a ticket; IT will verify your identity and reset MFA.
3. Unexpected MFA prompts you did not start mean someone knows your password: deny the prompt, change your password and open a ticket with priority high.
Never tell anyone your MFA code. IT will never ask for it.'),

('software-request', 'en', 'Requesting new software', 'software',
 'software install request application license program yazılım kurulum program lisans talep',
 'You cannot install software yourself; company computers allow only approved software.
1. Check the software center on your computer first; approved applications can be installed from there.
2. If the software is not there, open a ticket with category "software" and include: the software name, the version, why you need it, and your manager''s approval.
3. IT checks the license and security, then installs it for you.
Do not download software from the internet or use personal licenses on company devices.'),

('phishing-report', 'en', 'Reporting a phishing or suspicious email', 'access',
 'phishing suspicious email spam scam link attachment clicked oltalama şüpheli e-posta dolandırıcılık ek tıkladım',
 'If you receive a suspicious email:
1. Do not click links, open attachments or reply.
2. Report it with the "Report phishing" button in your mail client, or open a ticket with the sender and subject.
3. Then delete the email.
If you already clicked a link, opened an attachment or entered your password:
1. Disconnect the computer from the network (unplug the cable, turn off Wi-Fi) immediately.
2. Open a ticket with priority high, or call the IT help desk, right away.
3. Change your password from a different, clean device.
Do not try to clean the computer yourself. Reporting fast is more important than deleting the email.');
