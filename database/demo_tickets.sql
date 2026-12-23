-- SecureCore demo ticket'ları (deploy/demo-reset.sh çalıştırır; tek başına ÇALIŞTIRMAYIN).
--
-- Betik bu dosyadan önce START TRANSACTION + silme, sonra audit satırı + COMMIT gönderir ve şu
-- değişkenleri tanımlar: @alice, @bob (çalışan), @staff (operator) = users.id.
-- department_id portaldaki gibi istemciden değil, kullanıcının kendi kaydından gelir.
-- Tüm içerik kurgudur; tarihler çalıştırma anına görelidir (liste hep "güncel" görünür).

SET @alice_dept = (SELECT department_id FROM users WHERE id = @alice);
SET @bob_dept   = (SELECT department_id FROM users WHERE id = @bob);
SET @now = NOW();

-- 1) closed: tamamlanmış yaşam döngüsü
INSERT INTO tickets (user_id, department_id, category, priority, status, subject, created_at, updated_at) VALUES
(@bob, @bob_dept, 'hardware', 'normal', 'closed', 'Printer on 2nd floor (HR-PRN-02) prints blank pages',
 @now - INTERVAL 230 HOUR, @now - INTERVAL 202 HOUR);
SET @t = LAST_INSERT_ID();
INSERT INTO ticket_messages (ticket_id, sender, user_id, body, created_at) VALUES
(@t, 'user', @bob, 'Since this morning HR-PRN-02 prints blank pages. I restarted it and tried from two different computers, same result.', @now - INTERVAL 230 HOUR),
(@t, 'staff', @staff, 'Thanks for testing from two computers, that rules out the driver. The toner looks empty in the printer status page. I will replace it this afternoon.', @now - INTERVAL 227 HOUR),
(@t, 'staff', @staff, 'Toner replaced and a test page printed correctly. Could you confirm from your side?', @now - INTERVAL 223 HOUR),
(@t, 'user', @bob, 'Confirmed, printing works again. Thank you!', @now - INTERVAL 221 HOUR);

-- 2) resolved: yüksek öncelikli güvenlik olayı
INSERT INTO tickets (user_id, department_id, category, priority, status, subject, created_at, updated_at) VALUES
(@bob, @bob_dept, 'access', 'high', 'resolved', 'Clicked a link in a suspicious "salary update" email',
 @now - INTERVAL 172 HOUR, @now - INTERVAL 166 HOUR);
SET @t = LAST_INSERT_ID();
INSERT INTO ticket_messages (ticket_id, sender, user_id, body, created_at) VALUES
(@t, 'user', @bob, 'I got an email about a "salary update" and clicked the link. It opened a sign-in page that looked like ours. I did not enter my password. I unplugged the network cable.', @now - INTERVAL 172 HOUR),
(@t, 'staff', @staff, 'Disconnecting first was the right call. Please keep the computer offline and do not delete the email. I am checking the sign-in logs for your account now.', @now - INTERVAL 171 HOUR),
(@t, 'staff', @staff, 'No unusual sign-ins found and the malware scan is clean. The sender domain is now blocked. You can reconnect. As a precaution, please change your password from the self-service page.', @now - INTERVAL 167 HOUR),
(@t, 'user', @bob, 'Password changed, everything works. Thanks for the quick help.', @now - INTERVAL 166 HOUR);

-- 3) resolved: yazılım talebi
INSERT INTO tickets (user_id, department_id, category, priority, status, subject, created_at, updated_at) VALUES
(@alice, @alice_dept, 'software', 'low', 'resolved', 'Request: Wireshark on my workstation',
 @now - INTERVAL 145 HOUR, @now - INTERVAL 97 HOUR);
SET @t = LAST_INSERT_ID();
INSERT INTO ticket_messages (ticket_id, sender, user_id, body, created_at) VALUES
(@t, 'user', @alice, 'I need Wireshark (current stable version) to troubleshoot DHCP problems in the test VLAN. My manager has approved it.', @now - INTERVAL 145 HOUR),
(@t, 'staff', @staff, 'Approved for the test VLAN only. Please do not capture traffic on the office network. Installation is scheduled for tonight.', @now - INTERVAL 120 HOUR),
(@t, 'staff', @staff, 'Installed. Capture rights are limited to your account.', @now - INTERVAL 97 HOUR);

-- 4) in_progress: asistandan oluşmuş (user + bot), sonra personel devraldı
INSERT INTO tickets (user_id, department_id, category, priority, status, subject, created_at, updated_at) VALUES
(@bob, @bob_dept, 'network', 'normal', 'in_progress', 'Assistant: My VPN does not connect from home. What should I do?',
 @now - INTERVAL 51 HOUR, @now - INTERVAL 47 HOUR);
SET @t = LAST_INSERT_ID();
INSERT INTO ticket_messages (ticket_id, sender, user_id, body, created_at) VALUES
(@t, 'user', @bob, 'My VPN does not connect from home. What should I do?', @now - INTERVAL 51 HOUR),
(@t, 'bot', NULL, 'Try these steps:
1. Check that your internet connection works by opening any public website.
2. Quit the VPN client completely, then start it again and sign in with your company username and MFA.
3. Make sure the date and time of your computer are correct.
4. If you are on a hotel or public network, try a mobile hotspot.
If the error continues, open a ticket and include the exact error message.', @now - INTERVAL 51 HOUR),
(@t, 'staff', @staff, 'I can see that you already tried the assistant''s steps. Which error message does the VPN client show, and at what time did you last try?', @now - INTERVAL 49 HOUR),
(@t, 'user', @bob, 'It says "certificate validation failed". Last try was around 20:15.', @now - INTERVAL 48 HOUR),
(@t, 'staff', @staff, 'That points to an outdated client profile. I am preparing a new profile for your laptop.', @now - INTERVAL 47 HOUR);

-- 5) in_progress
INSERT INTO tickets (user_id, department_id, category, priority, status, subject, created_at, updated_at) VALUES
(@alice, @alice_dept, 'hardware', 'high', 'in_progress', 'Backup NAS reports a failing disk (bay 3)',
 @now - INTERVAL 30 HOUR, @now - INTERVAL 27 HOUR);
SET @t = LAST_INSERT_ID();
INSERT INTO ticket_messages (ticket_id, sender, user_id, body, created_at) VALUES
(@t, 'user', @alice, 'The backup NAS sent a SMART warning for the disk in bay 3 (reallocated sectors increasing). The RAID is still healthy.', @now - INTERVAL 30 HOUR),
(@t, 'staff', @staff, 'Replacement disk ordered, delivery is expected tomorrow. Please do not reboot the NAS until the disk is replaced and the rebuild has finished.', @now - INTERVAL 27 HOUR);

-- 6) in_progress: erişim talebi, onay bekliyor
INSERT INTO tickets (user_id, department_id, category, priority, status, subject, created_at, updated_at) VALUES
(@bob, @bob_dept, 'access', 'normal', 'in_progress', 'Access to the HR shared folder for a new colleague',
 @now - INTERVAL 26 HOUR, @now - INTERVAL 23 HOUR);
SET @t = LAST_INSERT_ID();
INSERT INTO ticket_messages (ticket_id, sender, user_id, body, created_at) VALUES
(@t, 'user', @bob, 'A new colleague joins HR on Monday and needs access to the HR shared folder.', @now - INTERVAL 26 HOUR),
(@t, 'staff', @staff, 'Folder access is granted through the HR group, not per person. I need written approval from the HR manager before adding the account. Could you ask them to confirm?', @now - INTERVAL 23 HOUR);

-- 7-9) open: henüz cevaplanmamış
INSERT INTO tickets (user_id, department_id, category, priority, status, subject, created_at, updated_at) VALUES
(@alice, @alice_dept, 'network', 'normal', 'open', 'Wi-Fi drops every few minutes in meeting room B',
 @now - INTERVAL 7 HOUR, @now - INTERVAL 7 HOUR);
INSERT INTO ticket_messages (ticket_id, sender, user_id, body, created_at) VALUES
(LAST_INSERT_ID(), 'user', @alice, 'In meeting room B the corporate Wi-Fi disconnects every 5-10 minutes. Three colleagues have the same problem; next door it works fine.', @now - INTERVAL 7 HOUR);

INSERT INTO tickets (user_id, department_id, category, priority, status, subject, created_at, updated_at) VALUES
(@bob, @bob_dept, 'account', 'high', 'open', 'Account keeps getting locked out',
 @now - INTERVAL 3 HOUR, @now - INTERVAL 3 HOUR);
INSERT INTO ticket_messages (ticket_id, sender, user_id, body, created_at) VALUES
(LAST_INSERT_ID(), 'user', @bob, 'My account was locked twice today although I did not mistype my password. I already updated the password on my phone. Could someone be guessing it?', @now - INTERVAL 3 HOUR);

INSERT INTO tickets (user_id, department_id, category, priority, status, subject, created_at, updated_at) VALUES
(@alice, @alice_dept, 'other', 'low', 'open', 'Second monitor for the new desk',
 @now - INTERVAL 1 HOUR, @now - INTERVAL 1 HOUR);
INSERT INTO ticket_messages (ticket_id, sender, user_id, body, created_at) VALUES
(LAST_INSERT_ID(), 'user', @alice, 'I moved to desk 4.12 and would like a second monitor (HDMI or DisplayPort). Not urgent.', @now - INTERVAL 1 HOUR);
