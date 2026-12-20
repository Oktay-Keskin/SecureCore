# Aşama 3A — Ollama ölçümleri (qwen2.5:1.5b, CPU-only)

Ortam: VirtualBox VM, 2 vCPU (AMD-V), 5.3 GB RAM, GPU yok. Servis sınırları: `CPUQuota=150%`,
`MemoryHigh=2G`, `MemoryMax=2560M`. Ayarlar `helpdesk.ini` ile aynı: `num_predict=400`, `num_ctx=4096`,
`temperature=0.2`. Script: `tests/helpdesk/bench.py`, sorular: `tests/helpdesk/questions.{tr,en}.txt`
(aynı 5 soru iki dilde), ham sonuç + cevaplar: `tests/helpdesk/results-3a.json`.

## Performans

| Ölçüm | Değer |
|---|---|
| Soğuk yükleme (`load_duration`, ilk istek) | **2.4 sn** (sonrakiler 0; `KEEP_ALIVE=30m`) |
| Üretim hızı | **~11.4 token/sn** (10.4–12.6) |
| Prompt işleme | ~65–69 token/sn |
| CPU | ~1.33 çekirdek (kota 1.5; kotaya yakın = CPU'ya bağlı iş yükü) |
| Servis belleği (cgroup, runner dahil, tepe) | **~1.2 GB** (`MemoryHigh` 2G'nin altında) |
| Toplam süre — EN | 4.7–29 sn (45–296 token, model kendisi bitiriyor) |
| Toplam süre — TR | 36–39 sn (hepsi 400 token sınırına dayandı) |

## Dil karşılaştırması

| | TR | EN |
|---|---|---|
| Tamamlanan | 4/5 (1 soru iki denemede de **500**) | 5/5 |
| Kendiliğinden biten cevap | 0/4 (hepsi `num_predict` sınırında kesildi) | 5/5 |
| Tekrar döngüsü | 4/4'te aynı cümle/kalıp tekrarı | yok |
| İçerik | Konu dışı/anlamsız kısımlar ("belgeyi kuyrukta tutan kişiyle iletişime geçin"), dilbilgisi hataları | Kısa, doğru, adım adım; çoğu "IT'ye başvurun / ticket" ile bitiyor |

**500 hatası:** gövde `{"error":"prediction aborted, token repeat limit reached"}` — Ollama'nın kendi
tekrar koruması, model döngüye girince üretimi kesiyor (TR "şüpheli e-posta" sorusu, iki denemede de).
İlk ölçüm turunda da başka bir TR sorusunda görüldü, tekrar denemede geçti → rastgele, TR'ye özgü.
3C'de PHP bunu hata olarak ele almalı: kullanıcıya "talep oluşturun" önerilir (graceful degradation).

**Öneri: helpdesk dili İngilizce (`language = "en"`).** 1.5B model Türkçede döngüye giriyor ve
anlamsız talimat üretiyor; bir yardım masasında yanlış talimat cevapsızlıktan kötü. İngilizce cevaplar
kısa olduğu için ortalama ~4 kat daha hızlı da dönüyor (TR her zaman 400 token × ~11 t/s ≈ 37 sn).
Türkçe gerekiyorsa seçenekler: `qwen2.5:3b` (~2× RAM, ~yarı hız; `MemoryHigh` yeniden ölçülmeli)
veya `repeat_penalty` ayarı (döngüyü azaltabilir, dilbilgisini düzeltmez) — ikisi de ölçülmedi.

Not (EN içerik): "şüpheli ek açıldı" cevabı "eki silin" diyor, "ağdan ayırın / hemen IT'ye bildirin"
öncelikli değil → 3B'deki KB makaleleri bu tür olay müdahalesi sırasını sabitlemeli.

## Yan bulgu
Log'da `error looking up system memory: open /proc/meminfo` uyarısı: `ProcSubset=pid` bilinçli olarak
`/proc/meminfo`'yu gizliyor. Ollama bunu sadece model yerleşimi tahmininde kullanıyor; gerçek sınır cgroup
(`MemoryMax`), model sorunsuz yüklendi → ayar korunuyor.
