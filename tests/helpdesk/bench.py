#!/usr/bin/env python3
"""Aşama 3A ölçümü: Ollama /api/chat ile yükleme süresi, token/sn, servis RAM/CPU.

Kullanım: python3 -I tests/helpdesk/bench.py ÇIKTI.json [model]
Sadece 127.0.0.1:11434'e bağlanır; root gerekmez (cgroup dosyaları herkese okunur).
Ayarlar helpdesk.ini ile aynı: num_predict 400, num_ctx 4096, temperature 0.2.
"""
import json, sys, threading, time, urllib.error, urllib.request
from pathlib import Path

URL = "http://127.0.0.1:11434/api/chat"
CG = Path("/sys/fs/cgroup/system.slice/ollama.service")
OPTS = {"num_predict": 400, "num_ctx": 4096, "temperature": 0.2}
SYSTEM = {
    "tr": "Sen bir şirketin IT yardım masası asistanısın. Kısa, net ve adım adım Türkçe cevap ver. "
          "Emin değilsen kullanıcıya destek talebi (ticket) açmasını öner.",
    "en": "You are a company IT helpdesk assistant. Answer briefly, clearly and step by step in English. "
          "If unsure, suggest the user open a support ticket.",
}

def post(body):
    req = urllib.request.Request(URL, json.dumps(body).encode(), {"Content-Type": "application/json"})
    with urllib.request.urlopen(req, timeout=600) as r:
        return json.load(r)

def cpu_usec():
    for line in (CG / "cpu.stat").read_text().splitlines():
        if line.startswith("usage_usec"):
            return int(line.split()[1])

class MemSampler(threading.Thread):
    """Servis cgroup'unun bellek kullanımını 0.2 sn'de bir örnekler (runner dahil)."""
    def __init__(self):
        super().__init__(daemon=True); self.peak = 0; self.stop = False
    def run(self):
        while not self.stop:
            self.peak = max(self.peak, int((CG / "memory.current").read_text())); time.sleep(0.2)

def main():
    out, model = sys.argv[1], (sys.argv[2] if len(sys.argv) > 2 else "qwen2.5:1.5b")
    here = Path(__file__).resolve().parent
    post({"model": model, "keep_alive": 0, "messages": []})   # modeli boşalt → ilk istek soğuk
    time.sleep(2)
    results = []
    for lang in ("tr", "en"):
        for q in (here / f"questions.{lang}.txt").read_text().strip().splitlines():
            s = MemSampler(); s.start(); c0, t0 = cpu_usec(), time.monotonic()
            body = {"model": model, "stream": False, "options": OPTS,
                    "messages": [{"role": "system", "content": SYSTEM[lang]},
                                 {"role": "user", "content": q}]}
            errors = []
            for _ in range(2):   # tek seferlik 500'ler görüldü → kaydet, bir kez yeniden dene
                try:
                    r = post(body); break
                except urllib.error.HTTPError as e:
                    errors.append(f"{e.code} {e.read()[:300]!r}")
            else:
                s.stop = True; s.join()
                results.append({"lang": lang, "question": q, "errors": errors}); print(lang, "FAIL", errors); continue
            wall = time.monotonic() - t0; cpu = (cpu_usec() - c0) / 1e6; s.stop = True; s.join()
            ns = 1e9
            results.append({
                "lang": lang, "question": q, "answer": r["message"]["content"],
                "wall_s": round(wall, 2), "load_s": round(r.get("load_duration", 0) / ns, 2),
                "prompt_tokens": r.get("prompt_eval_count", 0),
                "prompt_tps": round(r.get("prompt_eval_count", 0) / max(r.get("prompt_eval_duration", 1) / ns, 1e-9), 1),
                "gen_tokens": r.get("eval_count", 0),
                "gen_tps": round(r.get("eval_count", 0) / max(r.get("eval_duration", 1) / ns, 1e-9), 1),
                "cpu_cores_avg": round(cpu / wall, 2), "mem_peak_mb": round(s.peak / 2**20),
                "errors": errors,
            })
            x = results[-1]
            print(f"{lang} load={x['load_s']}s wall={x['wall_s']}s gen={x['gen_tokens']}tok "
                  f"{x['gen_tps']}t/s cpu={x['cpu_cores_avg']} mem={x['mem_peak_mb']}MB err={len(errors)}", flush=True)
    Path(out).write_text(json.dumps({"model": model, "options": OPTS, "results": results},
                                    ensure_ascii=False, indent=1))

if __name__ == "__main__":
    main()
