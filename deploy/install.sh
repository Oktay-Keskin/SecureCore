#!/usr/bin/env bash
#
# SecureCore deploy: repodaki rootfs/ dosyalarını, deploy/manifest'teki
# sahiplik/izinlerle sisteme kurar ve gerekirse servisleri reload eder.
#
#   sudo deploy/install.sh --dry-run    # ne değişecek? (diff gösterir, hiçbir şeye dokunmaz)
#   sudo deploy/install.sh              # kur
#   deploy/install.sh --prefix /tmp/x   # test: sahte bir köke kur (root gerekmez, servis işlemi yok)
#
# Güvenlik ilkeleri:
#   - İdempotent: içerik ve izin aynıysa dosyaya dokunulmaz.
#   - Atomik: dosya önce aynı dizinde geçici isimle yazılır, sonra mv ile değiştirilir.
#   - Yedekli: değişen her dosyanın eski hali /var/backups/securecore/deploy-<zaman>/ altına alınır.
#   - Doğrulamalı: nginx -t / sshd -t / php-fpm -t / fail2ban-client --test başarısızsa bu çalıştırmadaki tüm
#     değişiklikler geri alınır ve hiçbir servis reload edilmez.
#   - sshd ASLA reload/restart edilmez; UFW'ye dokunulmaz.

set -Eeuo pipefail
umask 077

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ROOTFS="$REPO_DIR/rootfs"
MANIFEST="$REPO_DIR/deploy/manifest"

DRY_RUN=0
PREFIX=""

usage() {
    sed -n '3,9p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

die()  {
    printf 'HATA: %s\n' "$*" >&2
    # Kurulumun ortasında durulursa yarım kalan değişiklikleri geri al (rollback aşağıda tanımlı)
    if [[ ${DRY_RUN:-1} -eq 0 && ${#CHANGED[@]} -gt 0 ]] && declare -F rollback >/dev/null; then
        trap - ERR
        rollback
    fi
    exit 1
}
log()  { printf '%s\n' "$*"; }
warn() { printf 'UYARI: %s\n' "$*" >&2; }

while [[ $# -gt 0 ]]; do
    case "$1" in
        -n|--dry-run) DRY_RUN=1 ;;
        --prefix)     PREFIX="${2:?--prefix bir dizin ister}"; shift ;;
        -h|--help)    usage; exit 0 ;;
        *)            usage >&2; die "bilinmeyen seçenek: $1" ;;
    esac
    shift
done

if [[ -n $PREFIX ]]; then
    PREFIX="$(realpath -m "$PREFIX")"
    [[ $PREFIX != / ]] || die "--prefix / olamaz; gerçek kurulum için --prefix vermeyin"
fi

IS_ROOT=0; [[ $EUID -eq 0 ]] && IS_ROOT=1
# LIVE = gerçek sisteme gerçek kurulum (servis işlemleri sadece bu modda)
LIVE=0; [[ -z $PREFIX && $DRY_RUN -eq 0 ]] && LIVE=1

if [[ $LIVE -eq 1 && $IS_ROOT -eq 0 ]]; then
    die "gerçek kurulum root ister: sudo $0  (önizleme için: --dry-run)"
fi

STAMP="$(date +%Y%m%d-%H%M%S)-$$"
BACKUP_DIR="$PREFIX/var/backups/securecore/deploy-$STAMP"

declare -a ENTRIES=()          # "type|path|owner|group|mode|action|target"
declare -A MANAGED=()          # path -> 1 (dosya, dizin, link)
declare -A MANAGED_X=()        # x ile kaldırılacak yollar
declare -A ACTIONS=()          # action -> 1 (bu çalıştırmada tetiklenen)
declare -a CHANGED=()          # değişen hedef yollar (geri alma sırası için)
declare -A BACKUP_OF=()        # hedef -> yedek yolu ("" = yeni oluşturuldu)
declare -a CHANGED_TIMERS=()                  # değişen tetikleyici birimler (*.timer, *.path)
declare -A NEW_UNITS=()                       # bu çalıştırmada İLK KEZ kurulan tetikleyiciler
N_CHANGED=0; N_SAME=0; N_UNREADABLE=0

# ---------------------------------------------------------------- geri alma
rollback() {
    [[ ${#CHANGED[@]} -eq 0 ]] && return 0
    warn "değişiklikler geri alınıyor..."
    local i dest bak
    for (( i=${#CHANGED[@]}-1; i>=0; i-- )); do
        dest="${CHANGED[$i]}"
        bak="${BACKUP_OF[$dest]:-}"
        if [[ -n $bak ]]; then
            if [[ $bak == meta:* ]]; then
                # dizin: sahiplik/izin geri yüklenir (x ile kaldırıldıysa önce yeniden oluşturulur)
                IFS=: read -r _ uid gid mode <<< "$bak"
                [[ -d $dest ]] || mkdir "$dest"
                [[ $IS_ROOT -eq 1 ]] && chown "$uid:$gid" "$dest"
                chmod "$mode" "$dest" || true
            else
                cp -a "$bak" "$dest.sc-rollback" && mv -fT "$dest.sc-rollback" "$dest"
            fi
            log "  geri yüklendi: $dest"
        else
            if [[ -d $dest && ! -L $dest ]]; then rmdir "$dest" 2>/dev/null || true
            else rm -f "$dest"; fi
            log "  kaldırıldı (yeni idi): $dest"
        fi
    done
    CHANGED=()
}

on_error() {
    local code=$? line=$1
    # $(...) alt kabuğunda da tetiklenir; geri almayı sadece ana kabuk yapsın
    [[ $BASHPID -eq $$ ]] || exit "$code"
    trap - ERR
    printf 'HATA: beklenmeyen hata (satır %s, kod %s)\n' "$line" "$code" >&2
    [[ $DRY_RUN -eq 0 ]] && rollback
    exit 1
}
trap 'on_error $LINENO' ERR

# ---------------------------------------------------------------- yardımcılar
norm_mode() { printf '%o' "$((8#$1))"; }          # 0640 -> 640, 2770 -> 2770

current_meta() {                                  # "owner group mode"
    stat -c '%U %G %a' "$1"
}

backup() {                                        # $1 = hedef (var olan)
    local dest="$1" bak="$BACKUP_DIR${1#"$PREFIX"}"
    if [[ -d $dest && ! -L $dest ]]; then
        # dizin: içerik değil, sadece sahiplik/izin saklanır
        BACKUP_OF[$dest]="meta:$(stat -c '%u:%g:%a' "$dest")"
        return
    fi
    mkdir -p "$(dirname "$bak")"
    cp -a "$dest" "$bak"
    BACKUP_OF[$dest]="$bak"
}

mark_changed() {                                  # $1 = hedef, $2 = action
    CHANGED+=("$1")
    [[ -v BACKUP_OF[$1] ]] || BACKUP_OF[$1]=""
    [[ $2 != none && $2 != runtime ]] && ACTIONS[$2]=1
    N_CHANGED=$((N_CHANGED + 1))
}

inaccessible() {                                  # üst dizin var ama girilemiyor (root olmadan önizleme)
    local parent; parent="$(dirname "$1")"
    while [[ ! -e $parent && $parent != / ]]; do parent="$(dirname "$parent")"; done
    [[ -d $parent && ! -x $parent ]]
}

apply_owner_mode() {                              # $1 hedef, $2 owner, $3 group, $4 mode
    if [[ $IS_ROOT -eq 1 ]]; then chown "$2:$3" "$1"; fi
    chmod "$4" "$1"
}

meta_ok() {                                       # $1 hedef, $2 owner, $3 group, $4 mode
    local o g m
    read -r o g m < <(current_meta "$1")
    [[ $m == "$(norm_mode "$4")" ]] || return 1
    # --prefix ile root olmadan sahiplik değiştirilemez; sadece izin kontrol edilir
    if [[ $IS_ROOT -eq 1 || -z $PREFIX ]]; then
        [[ $o == "$2" && $g == "$3" ]] || return 1
    fi
    return 0
}

# ---------------------------------------------------------------- manifest
[[ -f $MANIFEST ]] || die "manifest bulunamadı: $MANIFEST"
[[ -d $ROOTFS ]]   || die "rootfs bulunamadı: $ROOTFS"

lineno=0
while read -r type path owner group mode action target extra || [[ -n ${type:-} ]]; do
    lineno=$((lineno + 1))
    [[ -z ${type:-} || $type == \#* ]] && continue
    [[ -z ${extra:-} ]] || die "manifest:$lineno fazla sütun"
    [[ $path == /* && $path != *..* ]] || die "manifest:$lineno geçersiz yol: $path"
    case $type in
        f|d)
            [[ $mode =~ ^[0-7]{3,4}$ ]] || die "manifest:$lineno geçersiz izin: $mode"
            [[ -z ${target:-} ]] || die "manifest:$lineno hedef sadece l için"
            if [[ $IS_ROOT -eq 1 || -z $PREFIX ]]; then
                getent passwd "$owner" >/dev/null || die "manifest:$lineno kullanıcı yok: $owner (önce deploy/provision.sh)"
                getent group "$group"  >/dev/null || die "manifest:$lineno grup yok: $group (önce deploy/provision.sh)"
            fi
            ;;
        l)  [[ ${target:-} == /* ]] || die "manifest:$lineno link hedefi mutlak olmalı" ;;
        x)  [[ -z ${target:-} ]] || die "manifest:$lineno x için hedef verilmez"
            [[ ! -e $ROOTFS$path ]] || die "manifest:$lineno x olarak işaretli ama rootfs'te var: $path" ;;
        *)  die "manifest:$lineno bilinmeyen tür: $type" ;;
    esac
    case $action in
        none|nginx|systemd|sshd|php-fpm|fail2ban) ;;
        runtime) [[ $type == d ]] || die "manifest:$lineno runtime sadece d için" ;;
        *) die "manifest:$lineno bilinmeyen action: $action" ;;
    esac
    [[ -z ${MANAGED[$path]:-} ]] || die "manifest:$lineno tekrar eden yol: $path"
    MANAGED[$path]=1
    [[ $type == x ]] && MANAGED_X[$path]=1
    ENTRIES+=("$type|$path|$owner|$group|$mode|$action|${target:-}")
done < "$MANIFEST"

# rootfs <-> manifest tutarlılığı: izinsiz kurulan dosya olmasın
while IFS= read -r -d '' src; do
    rel="/${src#"$ROOTFS"/}"
    [[ -n ${MANAGED[$rel]:-} ]] || die "rootfs'te var ama manifest'te yok: $rel"
done < <(find "$ROOTFS" -type f -print0)

for entry in "${ENTRIES[@]}"; do
    IFS='|' read -r type path _ <<< "$entry"
    if [[ $type == f && ! -f $ROOTFS$path ]]; then
        die "manifest'te var ama rootfs'te yok: $path"
    fi
done

# ---------------------------------------------------------------- kurulum
if [[ $DRY_RUN -eq 1 ]]; then
    log "== ÖNİZLEME (hiçbir şey değiştirilmeyecek) — hedef: ${PREFIX:-/}"
else
    log "== KURULUM — hedef: ${PREFIX:-/}"
fi

install_dir() {
    local path=$1 owner=$2 group=$3 mode=$4 action=$5
    local dest="$PREFIX$path"
    if inaccessible "$dest"; then
        log "? okunamıyor (sudo ile çalıştırın): $path"
        N_UNREADABLE=$((N_UNREADABLE + 1)); return 0
    fi
    if [[ -e $dest && ! -d $dest ]]; then die "$dest dizin değil"; fi
    if [[ -d $dest ]]; then
        if meta_ok "$dest" "$owner" "$group" "$mode"; then
            N_SAME=$((N_SAME + 1)); return
        fi
        log "~ izin  $path  ($(current_meta "$dest") -> $owner $group $(norm_mode "$mode"))"
        [[ $DRY_RUN -eq 1 ]] && { N_CHANGED=$((N_CHANGED + 1)); return; }
        backup "$dest"
        apply_owner_mode "$dest" "$owner" "$group" "$mode"
        mark_changed "$dest" "$action"
    else
        log "+ dizin $path  ($owner $group $(norm_mode "$mode"))"
        [[ $DRY_RUN -eq 1 ]] && { N_CHANGED=$((N_CHANGED + 1)); return; }
        [[ -d $(dirname "$dest") || -n $PREFIX ]] || die "üst dizin yok: $(dirname "$path")"
        mkdir -p "$(dirname "$dest")"
        mkdir "$dest"
        apply_owner_mode "$dest" "$owner" "$group" "$mode"
        mark_changed "$dest" "$action"
    fi
}

install_file() {
    local path=$1 owner=$2 group=$3 mode=$4 action=$5
    local src="$ROOTFS$path" dest="$PREFIX$path"
    local same_content=0 same_meta=0

    if inaccessible "$dest"; then
        log "? okunamıyor (sudo ile çalıştırın): $path"
        N_UNREADABLE=$((N_UNREADABLE + 1)); return 0
    fi

    if [[ -e $dest || -L $dest ]]; then
        [[ -L $dest ]] && die "$dest bir sembolik link; beklenmiyor"
        if [[ ! -r $dest ]]; then
            log "? okunamıyor (sudo ile çalıştırın): $path"
            N_UNREADABLE=$((N_UNREADABLE + 1)); return
        fi
        cmp -s "$src" "$dest" && same_content=1
        meta_ok "$dest" "$owner" "$group" "$mode" && same_meta=1
        if [[ $same_content -eq 1 && $same_meta -eq 1 ]]; then
            N_SAME=$((N_SAME + 1)); return
        fi
        if [[ $same_content -eq 0 ]]; then
            log "~ içerik $path"
            [[ $DRY_RUN -eq 1 ]] && { diff -u --label "sistem:$path" --label "repo:$path" "$dest" "$src" | sed 's/^/    /' || true; }
        fi
        [[ $same_meta -eq 0 ]] && log "~ izin  $path  ($(current_meta "$dest") -> $owner $group $(norm_mode "$mode"))"
    else
        log "+ dosya $path  ($owner $group $(norm_mode "$mode"))"
    fi

    if [[ $DRY_RUN -eq 1 ]]; then N_CHANGED=$((N_CHANGED + 1)); return; fi

    local dir; dir="$(dirname "$dest")"
    [[ -d $dir || -n $PREFIX ]] || die "üst dizin yok: $(dirname "$path")"
    mkdir -p "$dir"

    local existed=0
    [[ -e $dest ]] && { existed=1; backup "$dest"; }

    if [[ $same_content -eq 1 ]]; then
        apply_owner_mode "$dest" "$owner" "$group" "$mode"
    else
        local tmp; tmp="$(mktemp "$dir/.sc-deploy.XXXXXX")"
        cat "$src" > "$tmp"
        apply_owner_mode "$tmp" "$owner" "$group" "$mode"
        mv -fT "$tmp" "$dest"
    fi
    mark_changed "$dest" "$action"
    # Tetikleyiciler (*.timer, *.path) ve [Install] bölümü olan sürekli servisler (ör. ollama.service)
    # değişince restart / ilk kurulumda enable --now edilir. Timer'ın tetiklediği oneshot servislerde
    # [Install] yoktur; onlara dokunulmaz (bir sonraki tetiklemede yeni hâli çalışır).
    if [[ $path == *.timer || $path == *.path ]] \
       || { [[ $path == /etc/systemd/system/*.service ]] && grep -q '^\[Install\]' "$src"; }; then
        CHANGED_TIMERS+=("$(basename "$path")")
        [[ $existed -eq 0 ]] && NEW_UNITS[$(basename "$path")]=1
    fi
    return 0
}

install_link() {
    local path=$1 target=$2 action=$3
    local dest="$PREFIX$path"
    if [[ -L $dest && $(readlink "$dest") == "$target" ]]; then
        N_SAME=$((N_SAME + 1)); return
    fi
    [[ -e $dest && ! -L $dest ]] && die "$dest var ve link değil; elle kontrol edin"
    log "+ link  $path -> $target"
    [[ $DRY_RUN -eq 1 ]] && { N_CHANGED=$((N_CHANGED + 1)); return; }
    mkdir -p "$(dirname "$dest")"
    [[ -L $dest ]] && backup "$dest"
    ln -sfnT "$target" "$dest"
    mark_changed "$dest" "$action"
}

remove_path() {                                   # x: bu yol sistemde OLMAMALI
    local path=$1 action=$2
    local dest="$PREFIX$path"
    if inaccessible "$dest"; then
        log "? okunamıyor (sudo ile çalıştırın): $path"
        N_UNREADABLE=$((N_UNREADABLE + 1)); return 0
    fi
    if [[ ! -e $dest && ! -L $dest ]]; then
        N_SAME=$((N_SAME + 1)); return 0
    fi
    local is_dir=0
    if [[ -d $dest && ! -L $dest ]]; then
        is_dir=1
        # Sadece BOŞ dizin kaldırılır; içinde ne olduğu bilinmeyen dizin asla silinmez.
        # (Önizlemede, aynı çalıştırmada kaldırılacak manifest dosyaları yok sayılır.)
        local child rel_child
        while IFS= read -r -d '' child; do
            rel_child="${child#"$PREFIX"}"
            [[ ${MANAGED_X[$rel_child]:-} == 1 && $DRY_RUN -eq 1 ]] && continue
            die "$path boş değil ($rel_child); x sadece boş dizini kaldırır"
        done < <(find "$dest" -mindepth 1 -maxdepth 1 -print0)
    fi
    log "- kaldır $path$([[ -L $dest ]] && echo " (link -> $(readlink "$dest"))")$([[ $is_dir -eq 1 ]] && echo " (boş dizin)")"
    [[ $DRY_RUN -eq 1 ]] && { N_CHANGED=$((N_CHANGED + 1)); return 0; }
    backup "$dest"                                # geri alma bu yedekten geri getirir
    if [[ $is_dir -eq 1 ]]; then rmdir "$dest"; else rm -f "$dest"; fi
    mark_changed "$dest" "$action"
}

# Önce dizinler, sonra dosya/linkler (sıra manifest sırası)
for entry in "${ENTRIES[@]}"; do
    IFS='|' read -r type path owner group mode action target <<< "$entry"
    if [[ $type == d ]]; then install_dir "$path" "$owner" "$group" "$mode" "$action"; fi
done
for entry in "${ENTRIES[@]}"; do
    IFS='|' read -r type path owner group mode action target <<< "$entry"
    case $type in
        f) install_file "$path" "$owner" "$group" "$mode" "$action" ;;
        l) install_link "$path" "$target" "$action" ;;
        x) remove_path "$path" "$action" ;;
    esac
done

# Yönetilen dizinlerde manifest dışı dosya var mı? (silinmez, sadece raporlanır)
for entry in "${ENTRIES[@]}"; do
    IFS='|' read -r type path _ _ _ action _ <<< "$entry"
    [[ $type == d && $action != runtime && -r $PREFIX$path && -x $PREFIX$path ]] || continue
    while IFS= read -r -d '' child; do
        rel="${child#"$PREFIX"}"
        [[ -n ${MANAGED[$rel]:-} ]] || warn "manifest dışı (dokunulmadı): $rel"
    done < <(find "$PREFIX$path" -mindepth 1 -maxdepth 1 ! -name '.sc-deploy.*' -print0)
done

# ---------------------------------------------------------------- doğrulama + servisler
validate_or_rollback() {                          # $1 açıklama, $2.. komut
    local what=$1; shift
    if ! "$@"; then
        warn "$what doğrulaması BAŞARISIZ"
        rollback
        die "kurulum geri alındı; hiçbir servis reload edilmedi"
    fi
}

if [[ $LIVE -eq 1 && $N_CHANGED -gt 0 ]]; then
    trap - ERR
    log "== Doğrulama"
    if [[ -n ${ACTIONS[sshd]:-} ]];    then validate_or_rollback "sshd"    /usr/sbin/sshd -t; fi
    if [[ -n ${ACTIONS[nginx]:-} ]];   then validate_or_rollback "nginx"   nginx -t -q; fi
    if [[ -n ${ACTIONS[php-fpm]:-} ]]; then validate_or_rollback "php-fpm" php-fpm8.5 -t; fi
    # fail2ban henüz kurulu değilse (ayar paketten önce kuruluyor) doğrulanacak bir şey yok
    if [[ -n ${ACTIONS[fail2ban]:-} ]] && command -v fail2ban-client >/dev/null; then
        validate_or_rollback "fail2ban" fail2ban-client --test
    fi

    log "== Servisler"
    svc() {                                       # $1 açıklama, $2.. komut (hata = uyarı)
        local what=$1; shift
        if "$@"; then log "$what"; else warn "$what BAŞARISIZ — elle kontrol edin"; fi
    }
    if [[ -n ${ACTIONS[systemd]:-} ]]; then
        svc "systemd: daemon-reload" systemctl daemon-reload
        # Değişen tetikleyici: etkinse restart. YENİ kurulan tetikleyici: enable --now (projenin kendi
        # birimi; kurulum sonunda çalışır durumda olmalı). Var olup admin'in bilerek kapattığı bir
        # birim ise yeniden açılmaz, sadece uyarılır.
        for t in "${CHANGED_TIMERS[@]}"; do
            if systemctl is-enabled --quiet "$t"; then
                svc "systemd: $t restart" systemctl restart "$t"
            elif [[ -n ${NEW_UNITS[$t]:-} ]]; then
                svc "systemd: $t enable --now (yeni birim)" systemctl enable --now "$t"
            else
                warn "$t etkin değil (dokunulmadı). Gerekirse: sudo systemctl enable --now $t"
            fi
        done
    fi
    # Sıra önemli: önce PHP-FPM (yeni havuzun soketi oluşsun), SONRA nginx (o sokete yönlensin).
    # Ters sırada nginx bir an olmayan sokete istek gönderir → 502.
    if [[ -n ${ACTIONS[php-fpm]:-} ]]; then
        svc "php8.5-fpm: reload" systemctl reload php8.5-fpm
        # reload asenkron (USR2): yönetilen havuzların soketleri gelene kadar en fazla 10 sn bekle
        for entry in "${ENTRIES[@]}"; do
            IFS='|' read -r type path _ <<< "$entry"
            [[ $type == f && $path == /etc/php/*/fpm/pool.d/*.conf ]] || continue
            sock="$(sed -n 's/^[[:space:]]*listen[[:space:]]*=[[:space:]]*\(\/[^[:space:];]*\).*/\1/p' "$path" | head -n1)"
            [[ -n $sock ]] || continue
            for _ in {1..20}; do [[ -S $sock ]] && break; sleep 0.5; done
            if [[ -S $sock ]]; then log "php-fpm: soket hazır $sock"
            else warn "php-fpm: $sock oluşmadı — journalctl -u php8.5-fpm"; fi
        done
    fi
    if [[ -n ${ACTIONS[nginx]:-} ]];   then svc "nginx: reload"      systemctl reload nginx; fi
    if [[ -n ${ACTIONS[fail2ban]:-} ]]; then
        if systemctl is-active --quiet fail2ban; then
            svc "fail2ban: reload" systemctl reload fail2ban
        else
            log "fail2ban çalışmıyor/kurulu değil: ayar yerinde, servis ilk açılışta okuyacak"
        fi
    fi
    if [[ -n ${ACTIONS[sshd]:-} ]]; then
        warn "SSH yapılandırması değişti ve 'sshd -t' ile doğrulandı, ama sshd reload EDİLMEDİ."
        warn "Etkinleştirmek için: mevcut oturumu AÇIK tutarak 'sudo systemctl reload ssh',"
        warn "sonra İKİNCİ bir oturumla bağlanmayı test edin."
    fi
    log "Yedek: $BACKUP_DIR"
fi

log "== Özet: $N_CHANGED değişiklik, $N_SAME aynı, $N_UNREADABLE okunamadı$([[ $DRY_RUN -eq 1 ]] && echo ' (önizleme)')"
[[ $N_UNREADABLE -eq 0 ]] || exit 3
