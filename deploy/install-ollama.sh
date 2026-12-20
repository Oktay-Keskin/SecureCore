#!/usr/bin/env bash
#
# SecureCore: Ollama'yı SADECE CPU bileşenleriyle kurar (resmi "curl | sh" yerine).
#
#   sudo deploy/install-ollama.sh            # indir, doğrula, kur
#   sudo deploy/install-ollama.sh --dry-run  # sadece ne yapılacağını göster
#
# Neden resmi install.sh değil: o betik root olarak kullanıcı/grup ekler, kendi systemd
# birimini yazar ve GPU sürücüsü arar. Burada:
#   - sürüm ve SHA256 SABİT (aşağıda); arşiv doğrulanmadan açılmaz
#   - arşivdeki GPU kütüphaneleri (cuda_*, rocm, vulkan, mlx… = lib/ollama/ ALT dizinleri)
#     kurulmaz; sadece bin/ollama + lib/ollama/ üst düzeyindeki CPU kütüphaneleri
#   - systemd birimi repoda: rootfs/etc/systemd/system/ollama.service (install.sh kurar)
#   - "ollama" sistem kullanıcısı: giriş yok, ev dizini yok (durum dizini systemd StateDirectory)
#
# Kaynak: https://github.com/ollama/ollama/releases (sha256sum.txt aynı sürüm sayfasında)

set -Eeuo pipefail
umask 022

VERSION=v0.40.25
ASSET=ollama-linux-amd64.tar.zst
SHA256=48dae470e2cf4a5d42d36dcf8a9364facef4bd277bf2a7a5e7518a9991d4ef99
URL="https://github.com/ollama/ollama/releases/download/${VERSION}/${ASSET}"
PREFIX=/usr/local/lib/ollama-${VERSION}     # sürüm başına ayrı dizin → geri dönüş kolay
LINK=/usr/local/lib/ollama                  # etkin sürüm
BIN=/usr/local/bin/ollama

die() { printf 'HATA: %s\n' "$*" >&2; exit 1; }
log() { printf '%s\n' "$*"; }

DRY_RUN=0
case "${1:-}" in -n|--dry-run) DRY_RUN=1 ;; "") ;; *) die "bilinmeyen seçenek: $1" ;; esac
[[ $EUID -eq 0 ]] || die "root gerekir: sudo $0"
command -v zstd >/dev/null || die "zstd yok: sudo apt install zstd"

log "Sürüm : $VERSION"
log "Kaynak: $URL"
log "SHA256: $SHA256"
log "Disk  : $(df -h --output=avail /var/tmp | tail -1 | tr -d ' ') boş (/var/tmp; arşiv ~1.8 GB + açılmış hali geçici)"
[[ $DRY_RUN -eq 1 ]] && { log "[önizleme] indirme/kurulum yapılmadı"; exit 0; }

if [[ -x $PREFIX/bin/ollama ]]; then
    log "zaten kurulu: $PREFIX"
else
    work="$(mktemp -d /var/tmp/ollama-dl.XXXXXX)"
    trap 'rm -rf "$work"' EXIT
    log "== indiriliyor"
    curl -fL --proto '=https' --tlsv1.2 -o "$work/$ASSET" "$URL"
    log "== doğrulanıyor"
    echo "$SHA256  $work/$ASSET" | sha256sum -c - || die "SHA256 uyuşmuyor, kurulmadı"

    log "== açılıyor (geçici)"
    mkdir "$work/x"
    tar --zstd -xf "$work/$ASSET" -C "$work/x" --no-same-owner
    [[ -x $work/x/bin/ollama ]] || die "arşivde bin/ollama yok"

    log "== kurulmayan GPU bileşenleri:"
    find "$work/x/lib/ollama" -mindepth 1 -maxdepth 1 -type d -exec du -sh {} + | sed 's|'"$work"'/x/||;s/^/   - /'

    log "== kuruluyor: $PREFIX (sadece CPU)"
    install -d -m 0755 "$PREFIX/bin" "$PREFIX/lib/ollama"
    install -m 0755 "$work/x/bin/ollama" "$PREFIX/bin/ollama"
    # Üst düzeydeki dosyalar = ggml tabanı + CPU arka uçları (alt dizinler GPU'ya ait)
    find "$work/x/lib/ollama" -mindepth 1 -maxdepth 1 \( -type f -o -type l \) \
        -exec cp -a -t "$PREFIX/lib/ollama" {} +
    chown -R root:root "$PREFIX"
    chmod -R go-w "$PREFIX"
fi

ln -sfn "$PREFIX" "$LINK"
ln -sfn "$LINK/bin/ollama" "$BIN"

if ! getent passwd ollama >/dev/null; then
    log "+ sistem kullanıcısı: ollama (nologin, ev dizini yok)"
    useradd --system --user-group --no-create-home --home-dir /var/lib/ollama \
            --shell /usr/sbin/nologin ollama
fi

log "== sonuç"
du -sh "$PREFIX"
ls -l "$PREFIX/lib/ollama"
"$BIN" --version 2>/dev/null || true
log "Sonraki adım: sudo deploy/install.sh (ollama.service kurulur ve başlatılır)"
