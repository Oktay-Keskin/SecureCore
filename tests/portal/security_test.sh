#!/usr/bin/env bash
#
# SecureCore çalışan portalı — güvenlik testi (Aşama 3B). Gerçek nginx + PHP-FPM üzerinden, curl ile.
#
#   tests/portal/security_test.sh <çalışanA> <çalışanB> [admin_kullanıcı]
#
# Şifreler read -s ile sorulur (argüman/ortam değişkeni/dosya yok). root gerekmez.
# İki FARKLI çalışan hesabı gerekir (deploy/create-employee.sh). Admin verilirse realm testleri
# admin oturumuyla da yapılır.
#
# Sıra önemli: nginx portal login limiti dakikada 6 POST (burst 5). Önce gecikme testi, sonra
# bekleme, sonra girişler; nginx limit testi EN SONDA (portal girişini ~1 dk 429'a düşürür).
# Not: test, A hesabında birkaç ticket ve "nouser-*" adına başarısız giriş kayıtları bırakır.

set -Euo pipefail

BASE=${SC_BASE:-https://127.0.0.1}
WORK=$(mktemp -d); trap 'rm -rf "$WORK"' EXIT
PASS=0; FAIL=0

[[ $# -ge 2 && $1 != "$2" ]] || { sed -n '4p' "$0" | sed 's/^# //'; exit 2; }
A=$1; B=$2; ADMIN=${3:-}

read -rsp "$A şifresi: " PW_A; echo
read -rsp "$B şifresi: " PW_B; echo
[[ -n $ADMIN ]] && { read -rsp "$ADMIN (admin) şifresi: " PW_ADMIN; echo; }

ok()   { PASS=$((PASS+1)); printf '  \e[32mOK\e[0m   %s\n' "$1"; }
bad()  { FAIL=$((FAIL+1)); printf '  \e[31mFAIL\e[0m %s  (%s)\n' "$1" "$2"; }
expect() { [[ $2 == "$3" ]] && ok "$1" || bad "$1" "beklenen $3, gelen $2"; }

# c <jar> <curl argümanları...> → HTTP kodu; gövde $WORK/body, başlıklar $WORK/head
c() { local jar=$1; shift
      curl -sk -o "$WORK/body" -D "$WORK/head" -w '%{http_code}' -b "$jar" -c "$jar" "$@"; }
csrf_of() { grep -o 'name="csrf" value="[0-9a-f]*"' "$WORK/body" | head -1 | sed 's/.*value="//; s/"$//'; }
cookie() { awk -v n="$2" '$6 == n { print $7 }' "$1" | tail -1; }   # jar'dan çerez değeri
location() { tr -d '\r' < "$WORK/head" | awk 'tolower($1) == "location:" { print $2 }'; }

# portal_login <jar> <user> <pass> → HTTP kodu
# Not: şifre --data-urlencode "password@-" ile stdin'den gider (curl argümanında görünmez).
# (<<< sona \n eklerdi → printf kullanılır.)
portal_login() { c "$1" "$BASE/portal/login.php" >/dev/null
                 local t; t=$(csrf_of)
                 printf '%s' "$3" | c "$1" "$BASE/portal/login.php" --data-urlencode "csrf=$t" \
                   --data-urlencode "username=$2" --data-urlencode "password@-"; }

echo "== 1. Oturumsuz erişim"
J0=$WORK/anon
expect "GET /portal/ oturumsuz → 302"            "$(c "$J0" "$BASE/portal/")" 302
expect "  yönlendirme /portal/login.php"         "$(location)" /portal/login.php
expect "GET /portal/ticket.php?id=1 → 302"       "$(c "$J0" "$BASE/portal/ticket.php?id=1")" 302
expect "GET /portal/layout.php (listede yok) → 404" "$(c "$J0" "$BASE/portal/layout.php")" 404
expect "GET /portal/logout.php (sadece POST) → 403" "$(c "$J0" "$BASE/portal/logout.php")" 403

echo "== 2. Kademeli gecikme (portal scope)"
JT=$WORK/throttle; U="nouser-$RANDOM$RANDOM"
for i in 1 2 3 4; do
    expect "yanlış giriş #$i → 401" "$(portal_login "$JT" "$U" 'wrong-password-123')" 401
done
expect "5. deneme süre dolmadan → 429 (PHP)" "$(portal_login "$JT" "$U" 'wrong-password-123')" 429
grep -q 'Too many failed attempts' "$WORK/body" && ok "  PHP mesajı (nginx sayfası değil)" || bad "  PHP mesajı" "gövde farklı"
grep -qi '^retry-after:' "$WORK/head" && ok "  Retry-After başlığı" || bad "  Retry-After" "yok"

echo "   (nginx kovası boşalsın diye 25 sn bekleniyor)"; sleep 25

echo "== 3. Girişler"
JA=$WORK/a; JB=$WORK/b
expect "$A girişi → 303" "$(portal_login "$JA" "$A" "$PW_A")" 303
expect "$B girişi → 303" "$(portal_login "$JB" "$B" "$PW_B")" 303
[[ $(cookie "$JA" SECUREPORTALSESSID) != "" ]] && ok "çerez adı SECUREPORTALSESSID" || bad "portal çerezi" "yok"
# Path'i sunucunun gönderdiği Set-Cookie'den oku: curl, jar'a yazarken sondaki '/'yi siler
# (jar'da "/portal" görünür). /portal/ doğru değerdir; RFC 6265'e göre ikisi de /portalX'e gitmez.
grep -qi '^set-cookie: SECUREPORTALSESSID=.*path=/portal/;' "$WORK/head" \
    && ok "Set-Cookie path=/portal/" || bad "çerez path" "$(grep -i '^set-cookie' "$WORK/head")"
unset PW_A PW_B

echo "== 4. Ticket oluşturma + XSS kaçışı"
c "$JA" "$BASE/portal/" >/dev/null; TA=$(csrf_of)
XSS='<script>alert(1)</script>"><img src=x onerror=alert(2)>'
code=$(c "$JA" "$BASE/portal/" --data-urlencode "csrf=$TA" --data-urlencode "subject=IDOR test $XSS" \
       --data-urlencode "body=line1
$XSS" -d category=software -d priority=normal)
expect "A ticket açar → 303" "$code" 303
TID=$(location | sed -n 's#.*id=\([0-9]*\).*#\1#p')
[[ $TID =~ ^[0-9]+$ ]] && ok "ticket id = $TID" || { bad "ticket id" "Location: $(location)"; TID=999999; }
expect "A kendi ticket'ını görür → 200" "$(c "$JA" "$BASE/portal/ticket.php?id=$TID")" 200
grep -q '&lt;script&gt;alert(1)&lt;/script&gt;' "$WORK/body" && ok "  <script> kaçışlanmış" || bad "  kaçış" "bulunamadı"
grep -q '<script>alert' "$WORK/body" && bad "  ham <script> sayfada!" "XSS" || ok "  ham <script> yok"
grep -q '<img src=x' "$WORK/body" && bad "  ham <img> sayfada!" "XSS" || ok "  ham <img onerror> yok"
grep -qi '^content-security-policy:.*script-src .self.' "$WORK/head" && ok "  CSP başlığı var" || bad "  CSP" "yok"
expect "A mesaj ekler → 303" "$(c "$JA" "$BASE/portal/ticket.php?id=$TID" --data-urlencode "csrf=$TA" -d body=follow-up)" 303

echo "== 5. IDOR (B, A'nın ticket'ına erişmeye çalışır)"
c "$JB" "$BASE/portal/" >/dev/null; TB=$(csrf_of)
grep -q "IDOR test" "$WORK/body" && bad "B'nin listesinde A'nın ticket'ı!" "IDOR" || ok "B'nin listesinde A'nın ticket'ı yok"
expect "B GET ticket #$TID → 404" "$(c "$JB" "$BASE/portal/ticket.php?id=$TID")" 404
cp "$WORK/body" "$WORK/idor404"
grep -q "IDOR test" "$WORK/body" && bad "  404 gövdesinde A'nın verisi!" "sızıntı" || ok "  404 gövdesinde veri yok"
expect "B POST mesaj → #$TID → 404" "$(c "$JB" "$BASE/portal/ticket.php?id=$TID" --data-urlencode "csrf=$TB" -d body=hacked)" 404
expect "B olmayan ticket → 404" "$(c "$JB" "$BASE/portal/ticket.php?id=4000000000")" 404
cmp -s "$WORK/body" "$WORK/idor404" && ok "  'başkasının' ve 'olmayan' 404 gövdesi aynı (varlık sızmaz)" \
    || bad "  404 gövdeleri farklı" "varlık sızabilir"
c "$JA" "$BASE/portal/ticket.php?id=$TID" >/dev/null
grep -q 'hacked' "$WORK/body" && bad "B'nin mesajı A'nın ticket'ına eklendi!" "IDOR" || ok "B'nin mesajı eklenmedi"
for q in 'id=abc' 'id=-1' 'id=0' 'id[]=1' "id=${TID}abc"; do
    expect "geçersiz $q → 404" "$(c "$JA" -g "$BASE/portal/ticket.php?$q")" 404
done

echo "== 6. CSRF"
expect "token'sız ticket → 400"   "$(c "$JA" "$BASE/portal/" -d subject=x -d body=x -d category=other -d priority=low)" 400
expect "yanlış token → 400"       "$(c "$JA" "$BASE/portal/" -d csrf=deadbeef -d subject=xxx -d body=x -d category=other -d priority=low)" 400
expect "B'nin token'ı A oturumunda → 400" "$(c "$JA" "$BASE/portal/" --data-urlencode "csrf=$TB" -d subject=xxx -d body=x -d category=other -d priority=low)" 400
expect "token'sız mesaj → 400"    "$(c "$JA" "$BASE/portal/ticket.php?id=$TID" -d body=x)" 400

echo "== 7. Girdi doğrulama"
L201=$(printf 'a%.0s' {1..201}); L4001=$(printf 'b%.0s' {1..4001})
expect "konu 201 karakter → 422" "$(c "$JA" "$BASE/portal/" --data-urlencode "csrf=$TA" -d "subject=$L201" -d body=x -d category=other -d priority=low)" 422
expect "açıklama 4001 karakter → 422" "$(c "$JA" "$BASE/portal/" --data-urlencode "csrf=$TA" -d subject=xyz -d "body=$L4001" -d category=other -d priority=low)" 422
expect "mesaj 4001 karakter → 422" "$(c "$JA" "$BASE/portal/ticket.php?id=$TID" --data-urlencode "csrf=$TA" -d "body=$L4001")" 422
expect "öncelik 'urgent' → 422"  "$(c "$JA" "$BASE/portal/" --data-urlencode "csrf=$TA" -d subject=xyz -d body=x -d category=other -d priority=urgent)" 422
expect "kategori dizi → 422"     "$(c "$JA" "$BASE/portal/" --data-urlencode "csrf=$TA" -d subject=xyz -d body=x -d 'category[]=other' -d priority=low)" 422
expect "boş açıklama → 422"      "$(c "$JA" "$BASE/portal/" --data-urlencode "csrf=$TA" -d subject=xyz -d 'body=   ' -d category=other -d priority=low)" 422

echo "== 8. Realm ayrımı"
SA=$(cookie "$JA" SECUREPORTALSESSID)
expect "portal jar ile GET / → 302 (panel)"          "$(c "$JA" "$BASE/")" 302
expect "portal jar ile /api/status.php → 401"        "$(c "$JA" "$BASE/api/status.php")" 401
# Saldırı: portal oturum kimliği panel çerezine elle yazılır. Guard realm'i görüp reddeder
# (ve o oturumu yok eder → bu yüzden B'nin oturumu kullanılır, A sonraki adımlarda lazım).
SB=$(cookie "$JB" SECUREPORTALSESSID)
expect "B'nin portal kimliği SECURECORESESSID olarak → /api/status.php 401" \
    "$(curl -sk -o /dev/null -w '%{http_code}' -H "Cookie: SECURECORESESSID=$SB" "$BASE/api/status.php")" 401
expect "  ...ve o oturum artık portalda da geçersiz → 302" "$(c "$JB" "$BASE/portal/")" 302
if [[ -n $ADMIN ]]; then
    JD=$WORK/admin
    c "$JD" "$BASE/login.php" >/dev/null; TD=$(csrf_of)
    expect "admin panel girişi → 303" "$(printf '%s' "$PW_ADMIN" | c "$JD" "$BASE/login.php" \
        --data-urlencode "csrf=$TD" --data-urlencode "username=$ADMIN" --data-urlencode "password@-")" 303
    unset PW_ADMIN
    expect "admin jar ile /portal/ → 302 (admin çerezi portalda geçersiz)" "$(c "$JD" "$BASE/portal/")" 302
    SD=$(cookie "$JD" SECURECORESESSID)
    expect "admin kimliği SECUREPORTALSESSID olarak → /portal/ 302" \
        "$(curl -sk -o /dev/null -w '%{http_code}' -H "Cookie: SECUREPORTALSESSID=$SD" "$BASE/portal/")" 302
    expect "  ...admin paneli bu denemeden sonra da açılmaz (oturum yok edildi) → 401" "$(c "$JD" "$BASE/api/status.php")" 401
else
    echo "   (admin kullanıcı verilmedi: admin oturumu testleri atlandı)"
fi

echo "== 9. Çıkış"
expect "GET logout → 403 (nginx)"   "$(c "$JA" "$BASE/portal/logout.php")" 403
expect "token'sız logout → 400"     "$(c "$JA" -X POST "$BASE/portal/logout.php")" 400
expect "  oturum hâlâ açık → 200"   "$(c "$JA" "$BASE/portal/")" 200
expect "geçerli logout → 303"       "$(c "$JA" "$BASE/portal/logout.php" --data-urlencode "csrf=$TA")" 303
expect "  sonra /portal/ → 302"     "$(c "$JA" "$BASE/portal/")" 302
expect "  eski kimlik elle → 302"   "$(curl -sk -o /dev/null -w '%{http_code}' -H "Cookie: SECUREPORTALSESSID=$SA" "$BASE/portal/")" 302

echo "== 10. nginx rate limit (portal girişi; ~1 dk kilitler)"
JN=$WORK/nginx; got429=0
for i in $(seq 1 10); do
    code=$(curl -sk -o "$WORK/body" -w '%{http_code}' -d csrf=x -d username=x -d password=x "$BASE/portal/login.php")
    if [[ $code == 429 ]] && grep -q 'href="/portal/login.php"' "$WORK/body"; then got429=1; break; fi
done
(( got429 )) && ok "nginx 429 + portal hata sayfası (/portal/login.php bağlantılı)" || bad "nginx 429" "10 POST'ta yok"
code=$(curl -sk -o /dev/null -w '%{http_code}' -d csrf=x -d username=x -d password=x "$BASE/login.php")
[[ $code != 429 ]] && ok "panel girişi ayrı kova → $code (429 değil)" || bad "panel girişi" "429 (kova ortak?)"

echo
printf 'Sonuç: %d OK, %d FAIL\n' "$PASS" "$FAIL"
cat <<EOF

Denetim kayıtlarını kontrol et (sudo):
  sudo mariadb securecore_db -e "SELECT created_at, action, user_id, username_attempted, details
    FROM audit_logs WHERE action LIKE 'PORTAL%' OR action LIKE 'TICKET%' ORDER BY id DESC LIMIT 25;"
Beklenen: PORTAL_LOGIN_FAILED/THROTTLED/SUCCESS, TICKET_CREATED, TICKET_MESSAGE_ADDED,
          TICKET_ACCESS_DENIED (#$TID, view + add message), PORTAL_SESSION_REVOKED yok, PORTAL_LOGOUT.
EOF
(( FAIL == 0 ))
