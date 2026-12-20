#!/usr/bin/env bash
#
# SecureCore çalışan portalı + Destek Talepleri — güvenlik testi (3B, 3C-1). Gerçek nginx + PHP-FPM, curl.
#
#   tests/portal/security_test.sh <çalışanA> <çalışanB> [admin|-] [operator viewer]
#
# Şifreler read -s ile sorulur (argüman/ortam değişkeni/dosya yok). root gerekmez.
# İki FARKLI çalışan hesabı gerekir (deploy/create-employee.sh). Admin verilirse realm testleri
# admin oturumuyla da yapılır ("-" = atla). operator + viewer verilirse bölüm 11 (panel /tickets/:
# rol ayrımı, cevap, durum geçişleri, viewer'ın yazamaması) çalışır (deploy/create-admin.sh --role).
#
# Sıra önemli: nginx portal login limiti dakikada 6 POST (burst 5). Önce gecikme testi, sonra
# bekleme, sonra girişler; nginx limit testi EN SONDA (portal girişini ~1 dk 429'a düşürür).
# Not: test, A hesabında birkaç ticket ve "nouser-*" adına başarısız giriş kayıtları bırakır.

set -Euo pipefail

BASE=${SC_BASE:-https://127.0.0.1}
WORK=$(mktemp -d); trap 'rm -rf "$WORK"' EXIT
PASS=0; FAIL=0

[[ $# -ge 2 && $1 != "$2" ]] || { sed -n '4p' "$0" | sed 's/^# //'; exit 2; }
A=$1; B=$2; ADMIN=${3:-}; OPER=${4:-}; VIEW=${5:-}
[[ $ADMIN == - ]] && ADMIN=
[[ -z $OPER || -n $VIEW ]] || { echo "operator verildiyse viewer da gerekli" >&2; exit 2; }

read -rsp "$A şifresi: " PW_A; echo
read -rsp "$B şifresi: " PW_B; echo
[[ -n $ADMIN ]] && { read -rsp "$ADMIN (admin) şifresi: " PW_ADMIN; echo; }
[[ -n $OPER ]] && { read -rsp "$OPER (operator) şifresi: " PW_OPER; echo
                    read -rsp "$VIEW (viewer) şifresi: " PW_VIEW; echo; }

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
# panel_login <jar> <user> <pass> → HTTP kodu (aynı yöntem, panel girişi)
panel_login() { c "$1" "$BASE/login.php" >/dev/null
                local t; t=$(csrf_of)
                printf '%s' "$3" | c "$1" "$BASE/login.php" --data-urlencode "csrf=$t" \
                  --data-urlencode "username=$2" --data-urlencode "password@-"; }

# must_login <etiket> <HTTP kodu>: giriş 303 değilse testi hemen durdur. Yanlış şifre / oluşturulmamış
# hesap, sonraki her kontrolü 302'ye düşürüp onlarca zincirleme FAIL üretiyordu.
must_login() { if [[ $2 == 303 ]]; then ok "$1 girişi → 303"
               else printf '\e[31m%s girişi başarısız (HTTP %s), test durduruldu.\e[0m\n' "$1" "$2" >&2; exit 1; fi; }

echo "== 0. Panel hesaplarının girişi (önce doğrulanır; portal girişleri bölüm 3'te)"
# Portal girişleri burada YAPILMAZ: bölüm 2'deki gecikme testi portal nginx kovasını (6/dk, burst 5)
# kullanır; önüne 2 giriş eklemek PHP 429'u yerine nginx 429'u tetikleyebilir.
JD2=$WORK/admin2; JO=$WORK/oper; JV=$WORK/view
[[ -n $ADMIN ]] && must_login "$ADMIN (admin)"    "$(panel_login "$JD2" "$ADMIN" "$PW_ADMIN")"
if [[ -n $OPER ]]; then
    must_login "$OPER (operator)" "$(panel_login "$JO" "$OPER" "$PW_OPER")"
    expect "  yönlendirme /tickets/" "$(location)" /tickets/
    must_login "$VIEW (viewer)"   "$(panel_login "$JV" "$VIEW" "$PW_VIEW")"
    expect "  yönlendirme /tickets/" "$(location)" /tickets/
    unset PW_OPER PW_VIEW
fi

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
must_login "$A (çalışan)" "$(portal_login "$JA" "$A" "$PW_A")"
must_login "$B (çalışan)" "$(portal_login "$JB" "$B" "$PW_B")"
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
    expect "admin jar ile /portal/ → 302 (admin çerezi portalda geçersiz)" "$(c "$JD" "$BASE/portal/")" 302
    SD=$(cookie "$JD" SECURECORESESSID)
    expect "admin kimliği SECUREPORTALSESSID olarak → /portal/ 302" \
        "$(curl -sk -o /dev/null -w '%{http_code}' -H "Cookie: SECUREPORTALSESSID=$SD" "$BASE/portal/")" 302
    expect "  ...admin paneli bu denemeden sonra da açılmaz (oturum yok edildi) → 401" "$(c "$JD" "$BASE/api/status.php")" 401
else
    echo "   (admin kullanıcı verilmedi: admin oturumu testleri atlandı)"
fi

echo "== 11. Destek Talepleri (panel /tickets/, 3C-1)"
expect "oturumsuz GET /tickets/ → 302"           "$(c "$WORK/anon11" "$BASE/tickets/")" 302
expect "  yönlendirme /login.php"                "$(location)" /login.php
expect "çalışan (portal) jar ile /tickets/ → 302" "$(c "$JA" "$BASE/tickets/")" 302
expect "GET /tickets/layout.php (listede yok) → 404" "$(c "$WORK/anon11" "$BASE/tickets/layout.php")" 404
expect "POST /tickets/ (sadece GET) → 403 (nginx)" "$(c "$WORK/anon11" -X POST "$BASE/tickets/")" 403
if [[ -n $OPER ]]; then
    for J in "$JO" "$JV"; do
        r=$([[ $J == "$JO" ]] && echo operator || echo viewer)
        expect "$r GET / (dashboard) → 403"     "$(c "$J" "$BASE/")" 403
        expect "$r /api/status.php → 403"       "$(c "$J" "$BASE/api/status.php")" 403
        expect "$r /api/logs.php → 403"         "$(c "$J" "$BASE/api/logs.php")" 403
        expect "  403 sonrası oturum korunur: /tickets/ → 200" "$(c "$J" "$BASE/tickets/")" 200
    done

    # Liste + filtreler (A'nın 4. bölümdeki ticket'ı: #$TID, durum open, konu XSS içerir)
    expect "operator liste → 200" "$(c "$JO" "$BASE/tickets/")" 200
    grep -q "ticket.php?id=$TID\"" "$WORK/body" && ok "  #$TID listede" || bad "  #$TID listede" "yok"
    grep -q '<script>alert' "$WORK/body" && bad "  ham <script> listede!" "XSS" || ok "  listede ham <script> yok"
    expect "?status=open → 200"  "$(c "$JO" "$BASE/tickets/?status=open")" 200
    grep -q "ticket.php?id=$TID\"" "$WORK/body" && ok "  #$TID open filtresinde" || bad "  open filtresi" "#$TID yok"
    expect "?status=closed&priority=high → 200" "$(c "$JO" "$BASE/tickets/?status=closed&priority=high")" 200
    grep -q "ticket.php?id=$TID\"" "$WORK/body" && bad "  filtre çalışmıyor" "#$TID göründü" || ok "  #$TID closed filtresinde yok"
    expect "?status=bogus → 422"   "$(c "$JO" "$BASE/tickets/?status=bogus")" 422
    expect "?status[]=open → 422"  "$(c "$JO" -g "$BASE/tickets/?status[]=open")" 422
    expect "?priority=urgent → 422" "$(c "$JO" "$BASE/tickets/?priority=urgent")" 422

    # Detay
    expect "operator detay #$TID → 200" "$(c "$JO" "$BASE/tickets/ticket.php?id=$TID")" 200
    TO=$(csrf_of)
    grep -q '&lt;script&gt;alert(1)&lt;/script&gt;' "$WORK/body" && ok "  konu/mesaj kaçışlanmış" || bad "  kaçış" "bulunamadı"
    grep -q '<script>alert' "$WORK/body" && bad "  ham <script> detayda!" "XSS" || ok "  detayda ham <script> yok"
    for q in 'id=abc' 'id=0' 'id[]=1' 'id=4000000000'; do
        expect "detay geçersiz/olmayan $q → 404" "$(c "$JO" -g "$BASE/tickets/ticket.php?$q")" 404
    done
    T="$BASE/tickets/ticket.php?id=$TID"

    # Personel cevabı (+ girdi doğrulama, CSRF)
    expect "operator cevap (XSS içerikli) → 303" "$(c "$JO" "$T" --data-urlencode "csrf=$TO" -d action=reply --data-urlencode "body=staff-reply-ok $XSS")" 303
    expect "cevap token'sız → 400"         "$(c "$JO" "$T" -d action=reply -d body=x)" 400
    expect "cevap yanlış token → 400"      "$(c "$JO" "$T" -d csrf=deadbeef -d action=reply -d body=x)" 400
    expect "cevap 4001 karakter → 422"     "$(c "$JO" "$T" --data-urlencode "csrf=$TO" -d action=reply -d "body=$L4001")" 422
    expect "cevap body dizi → 422"         "$(c "$JO" "$T" --data-urlencode "csrf=$TO" -d action=reply -d 'body[]=x')" 422
    expect "cevap boş → 422"               "$(c "$JO" "$T" --data-urlencode "csrf=$TO" -d action=reply -d 'body=   ')" 422
    expect "action=delete → 422"           "$(c "$JO" "$T" --data-urlencode "csrf=$TO" -d action=delete)" 422
    expect "action dizi → 422"             "$(c "$JO" "$T" --data-urlencode "csrf=$TO" -d 'action[]=reply' -d body=x)" 422
    expect "olmayan ticket'a cevap → 404"  "$(c "$JO" "$BASE/tickets/ticket.php?id=4000000000" --data-urlencode "csrf=$TO" -d action=reply -d body=x)" 404
    expect "A portalda kendi ticket'ı → 200" "$(c "$JA" "$BASE/portal/ticket.php?id=$TID")" 200
    grep -q '<strong>IT Support</strong>' "$WORK/body" && ok "  cevap 'IT Support' olarak görünüyor" || bad "  personel cevabı" "portalda yok"
    # Bulgu (3C-1): panel giriş adı portala sızmamalı (kaba kuvvet hedefi). Admin adı da aranır.
    for n in "$OPER" "$VIEW" ${ADMIN:+"$ADMIN"}; do
        grep -qiwF -- "$n" "$WORK/body" && bad "  portal HTML'inde personel kullanıcı adı '$n'" "sızıntı" \
            || ok "  portal HTML'inde personel kullanıcı adı '$n' yok"
    done
    grep -q 'staff-reply-ok &lt;script&gt;' "$WORK/body" && ok "  cevaptaki XSS portalda kaçışlanmış" || bad "  cevap kaçışı" "bulunamadı"

    # Viewer: sadece okur. Form yok; elle POST → 403 ve hiçbir şey değişmez.
    expect "viewer detay → 200" "$(c "$JV" "$T")" 200
    TV=$(csrf_of)
    grep -q 'name="action"' "$WORK/body" && bad "  viewer'a form gösterildi" "action alanı" || ok "  viewer'a form yok"
    grep -q 'Read-only' "$WORK/body" && ok "  'Read-only' notu" || bad "  Read-only notu" "yok"
    expect "viewer cevap POST (geçerli token) → 403" "$(c "$JV" "$T" --data-urlencode "csrf=$TV" -d action=reply -d body=viewer-was-here)" 403
    expect "viewer durum POST → 403"  "$(c "$JV" "$T" --data-urlencode "csrf=$TV" -d action=status -d status=in_progress)" 403
    expect "viewer token'sız POST → 403 (rol, CSRF'ten önce)" "$(c "$JV" "$T" -d action=status -d status=resolved)" 403
    c "$JO" "$T" >/dev/null
    grep -q 'viewer-was-here' "$WORK/body" && bad "viewer'ın cevabı eklendi!" "yetki" || ok "viewer'ın cevabı eklenmedi"
    grep -q 'class="badge open"' "$WORK/body" && ok "durum hâlâ open (viewer değiştiremedi)" || bad "durum" "open değil"

    # Durum geçişleri: open→in_progress→resolved→in_progress (yeniden aç)→resolved→closed; diğerleri 409
    st() { c "$JO" "$T" --data-urlencode "csrf=$TO" -d action=status "$@"; }
    expect "status dizi → 422"                 "$(st -d 'status[]=closed')" 422
    expect "status=bogus → 422"                "$(st -d status=bogus)" 422
    expect "open → closed (atlama) → 409"      "$(st -d status=closed)" 409
    expect "open → open → 409"                 "$(st -d status=open)" 409
    expect "open → in_progress → 303"          "$(st -d status=in_progress)" 303
    expect "in_progress → closed → 409"        "$(st -d status=closed)" 409
    expect "in_progress → resolved → 303"      "$(st -d status=resolved)" 303
    expect "resolved → in_progress (yeniden aç) → 303" "$(st -d status=in_progress)" 303
    expect "in_progress → resolved → 303"      "$(st -d status=resolved)" 303
    expect "resolved → open → 409"             "$(st -d status=open)" 409
    expect "resolved → closed → 303"           "$(st -d status=closed)" 303
    expect "closed → in_progress → 409 (son durum)" "$(st -d status=in_progress)" 409
    expect "kapalıya personel cevabı → 409"   "$(c "$JO" "$T" --data-urlencode "csrf=$TO" -d action=reply -d body=late)" 409
    expect "kapalıya çalışan mesajı → 409"    "$(c "$JA" "$BASE/portal/ticket.php?id=$TID" --data-urlencode "csrf=$TA" -d body=late)" 409
    c "$JO" "$T" >/dev/null
    grep -q 'class="badge closed"' "$WORK/body" && ok "  panelde durum closed" || bad "  durum" "closed değil"
    grep -q 'name="action"' "$WORK/body" && bad "  kapalı ticket'ta form var" "action" || ok "  kapalı ticket'ta form yok"

    if [[ -n $ADMIN ]]; then
        expect "admin /tickets/ → 200"  "$(c "$JD2" "$BASE/tickets/")" 200
        c "$JD2" -g "$BASE/api/logs.php?action=ACCESS_DENIED_ROLE&per_page=100" >/dev/null
        grep -q "Role viewer denied: POST /tickets/ticket.php" "$WORK/body" && ok "  audit: viewer POST → ACCESS_DENIED_ROLE" || bad "  audit ACCESS_DENIED_ROLE" "yok"
        c "$JD2" -g "$BASE/api/logs.php?action=TICKET_STATUS_CHANGED&per_page=100" >/dev/null
        grep -q "Ticket #$TID status resolved -> closed" "$WORK/body" && ok "  audit: TICKET_STATUS_CHANGED" || bad "  audit TICKET_STATUS_CHANGED" "yok"
        c "$JD2" -g "$BASE/api/logs.php?action=TICKET_STAFF_REPLY&per_page=100" >/dev/null
        grep -q "ticket #$TID" "$WORK/body" && ok "  audit: TICKET_STAFF_REPLY" || bad "  audit TICKET_STAFF_REPLY" "yok"
    fi
else
    echo "   (operator/viewer verilmedi: rol testleri atlandı)"
fi
unset PW_ADMIN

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
    FROM audit_logs WHERE action LIKE 'PORTAL%' OR action LIKE 'TICKET%' OR action = 'ACCESS_DENIED_ROLE'
    ORDER BY id DESC LIMIT 40;"
Beklenen: PORTAL_LOGIN_FAILED/THROTTLED/SUCCESS, TICKET_CREATED, TICKET_MESSAGE_ADDED,
          TICKET_ACCESS_DENIED (#$TID, view + add message), PORTAL_SESSION_REVOKED yok, PORTAL_LOGOUT;
          (3C-1) TICKET_STAFF_REPLY, TICKET_STATUS_CHANGED ×5, ACCESS_DENIED_ROLE (operator/viewer).
EOF
(( FAIL == 0 ))
