#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
docs-check.py — o FISCAL da documentação do WP Admin Toolkit (`_docs/`).

Só bytes, padrões e ponteiros — nada semântico. Ele PROPÕE; quem decide é o owner.
Regras de onde cada fato mora: _docs/REGRAS_CONDUTA.md §6–§7.

O que confere:
  1. orçamento em BYTES de cada doc vivo (tabela ORCAMENTOS abaixo), guias e sessões;
  2. no mapa (SCRIPTS-LOGIC.md): linhas acima de 400 caracteres e padrões de HISTÓRIA
     (datas, "até <nº>", REMOVID, DELETAD, RE-MEDID) — história mora na sessão, não no mapa;
  3. CHANGELOG: entrada mais recente acima de 1,5 KB;
  4. tag "⚠️ RASCUNHO — …" (a forma do REGRAS §6) em qualquer doc vivo;
  5. sessões (_docs/sessoes/): nome fora do padrão, número duplicado, sessão sem "Resumo:"
     com mais de 7 dias, sessão ainda presa como bloco no MEMORIA.md;
  6. ponteiros "Sessão N" sem destino nos docs vivos;
  7. ponteiros de caminho: `_docs/plans/…` que não existe nem consta da tabela do
     plans/README.md, `_docs/arquivo/…` inexistente;
  8. versão: header `Version:` × define WPAT_VERSION × entrada mais recente do CHANGELOG ×
     tag git vX.Y.Z × zip em dist/;
  9. telemetria: quanto o /contexto lê.

  --regenerar  reescreve o índice de sessões no MEMORIA.md (entre <!-- indice:inicio --> e
               <!-- indice:fim -->) a partir de _docs/sessoes/*.md.

Uso (de qualquer diretório):
  python3 _docs/docs-check.py              # relatório; sai com 1 se houver ❌
  python3 _docs/docs-check.py --regenerar

Só stdlib; roda no /usr/bin/python3 (3.9) da máquina.
"""
import re
import subprocess
import sys
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
DOCS = ROOT / "_docs"
KB = 1024

ORCAMENTOS = {
    "_docs/CONTEXTO.md": 16 * KB,
    "_docs/STATUS.md": 12 * KB,
    "_docs/MEMORIA.md": 16 * KB,          # índice: ~1 KB de cabeçalho + ~150 bytes por sessão
    "_docs/SCRIPTS-LOGIC.md": 100 * KB,   # o que segura o crescimento é a regra de 400 caracteres por linha
    "_docs/CHANGELOG.md": 120 * KB,
    "_docs/REGRAS_CONDUTA.md": 10 * KB,
}
ORCAMENTO_GUIA = 30 * KB
ORCAMENTO_SESSAO = 20 * KB
MAPA_LINHA_MAX = 400           # caracteres por linha do mapa
CHANGELOG_ENTRADA_MAX = 1536   # 1,5 KB por versão
RESUMO_PRAZO_DIAS = 7

PADROES_HISTORIA = [
    (r"\b\d{2}/\d{2}/20\d{2}\b", "data dd/mm/aaaa"),
    (r"\baté \d", '"até <nº>"'),
    (r"REMOVID", "REMOVID*"),
    (r"DELETAD", "DELETAD*"),
    (r"RE-MEDID", "RE-MEDID*"),
]

EXT_TEXTO = {".md", ".js", ".html", ".css", ".py", ".sh", ".json", ".txt", ".php"}
PASTAS_FORA = {"versions", "dist", ".git", "node_modules", "__pycache__", "_design-system"}

RX_SESSAO_ARQ = re.compile(r"^S(\d{3})-(\d{4}-\d{2}-\d{2})-(.+)\.md$")
RX_REF_SESSAO = re.compile(r"Sess(?:ão|ões)\s+(\d+)(?:\s*(?:e|–|-|a|,)\s*(\d+))?")
RX_PLAN = re.compile(r"_docs/plans/[\w./\-]+?\.(?:md|diff)")
RX_ARQ = re.compile(r"_docs/arquivo/[\w./\-]+?\.(?:md|diff|sh|html)")
RX_RASCUNHO = re.compile(r"⚠️ RASCUNHO\s*[—–-]")          # a forma do REGRAS §6; a menção à tag em prosa não conta
MARCA_INI, MARCA_FIM = "<!-- indice:inicio -->", "<!-- indice:fim -->"

VERM, AMAR, OK, INFO = "❌", "⚠️", "✅", "ℹ️"
contagem = {VERM: 0, AMAR: 0}


def diga(nivel, msg):
    if nivel in contagem:
        contagem[nivel] += 1
    print(f"  {nivel} {msg}")


def secao(titulo):
    print(f"\n{titulo}")


def kb(n):
    return f"{n / KB:.1f}".replace(".", ",") + " KB"


def ler(p):
    return p.read_text(encoding="utf-8", errors="replace")


def rel(p):
    try:
        return str(p.relative_to(ROOT))
    except ValueError:
        return str(p)


def linhas_sem_codigo(texto):
    dentro = False
    for i, l in enumerate(texto.splitlines(), 1):
        if l.strip().startswith("```"):
            dentro = not dentro
            continue
        if not dentro:
            yield i, l


def rotulo(linha):
    m = re.match(r"\|\s*`([^`]+)`", linha)
    return m.group(1) if m else linha.strip()[:40]


# ---------- 1. orçamentos ----------
def check_orcamentos():
    secao("1. Orçamentos (bytes) dos docs vivos")

    def um(p, lim):
        n = p.stat().st_size
        if n <= lim:
            diga(OK, f"{rel(p)}: {kb(n)} ≤ {kb(lim)}")
        else:
            diga(VERM, f"{rel(p)}: {kb(n)} > {kb(lim)} ({n / lim:.1f}×)")

    for r, lim in ORCAMENTOS.items():
        p = ROOT / r
        if p.exists():
            um(p, lim)
        else:
            diga(VERM, f"{r}: não existe")
    for p in sorted((DOCS / "guias").glob("GUIA-*.md")):
        um(p, ORCAMENTO_GUIA)
    sess = DOCS / "sessoes"
    if sess.is_dir():
        grandes = [p for p in sorted(sess.glob("*.md")) if p.stat().st_size > ORCAMENTO_SESSAO]
        for p in grandes:
            um(p, ORCAMENTO_SESSAO)
        if not grandes:
            diga(OK, f"todas as sessões ≤ {kb(ORCAMENTO_SESSAO)}")


# ---------- 2. mapa ----------
def check_mapa():
    secao(f"2. Mapa (SCRIPTS-LOGIC.md): linhas ≤ {MAPA_LINHA_MAX} caracteres, sem história")
    p = DOCS / "SCRIPTS-LOGIC.md"
    if not p.exists():
        diga(VERM, "SCRIPTS-LOGIC.md não encontrado")
        return
    texto = ler(p)
    longas = [(i, l) for i, l in linhas_sem_codigo(texto) if len(l) > MAPA_LINHA_MAX]
    if longas:
        piores = sorted(longas, key=lambda t: -len(t[1]))[:5]
        diga(VERM, f"{len(longas)} linhas acima de {MAPA_LINHA_MAX} caracteres — as piores: "
                   + "; ".join(f"L{i} ({len(l)}): {rotulo(l)}" for i, l in piores))
    else:
        diga(OK, f"nenhuma linha acima de {MAPA_LINHA_MAX} caracteres")
    for padrao, nome in PADROES_HISTORIA:
        rx = re.compile(padrao)
        achados = [(i, m.group(0)) for i, l in linhas_sem_codigo(texto) for m in rx.finditer(l)]
        if achados:
            ex = ", ".join(f"L{i} «{s}»" for i, s in achados[:3])
            diga(VERM, f"{len(achados)}× {nome} no mapa (história — a casa é a sessão): {ex}…")
        else:
            diga(OK, f"sem {nome}")


# ---------- 3. changelog ----------
def entradas_changelog():
    p = DOCS / "CHANGELOG.md"
    if not p.exists():
        return None
    entradas = []
    for s in re.split(r"(?m)^(?=## \[)", ler(p)):
        m = re.match(r"## \[([^\]]+)\]", s)
        if m and m.group(1) not in ("Unreleased", "X.X.X"):
            entradas.append((m.group(1), len(s.encode("utf-8"))))
    return entradas


def check_changelog():
    secao(f"3. CHANGELOG: entrada curta (≤ {kb(CHANGELOG_ENTRADA_MAX)} por versão)")
    reais = entradas_changelog()
    if reais is None:
        diga(VERM, "CHANGELOG.md não encontrado")
        return
    if not reais:
        diga(INFO, "sem entradas de versão")
        return
    v, n = reais[0]
    if n > CHANGELOG_ENTRADA_MAX:
        diga(VERM, f"entrada mais recente [{v}] tem {kb(n)} — porquês e medições vão para a sessão")
    else:
        diga(OK, f"entrada mais recente [{v}]: {kb(n)}")
    gordas = sum(1 for _, n in reais if n > CHANGELOG_ENTRADA_MAX)
    diga(INFO if gordas else OK,
         f"{gordas} de {len(reais)} entradas acima de {kb(CHANGELOG_ENTRADA_MAX)} (as antigas não se reescrevem)")


# ---------- 4. rascunhos ----------
def docs_vivos():
    lista = [p for p in DOCS.glob("*.md") if p.name != "REGRAS_CONDUTA.md"]
    for sub in ("guias", "plans", "sessoes"):
        lista += list((DOCS / sub).glob("*.md"))
    return sorted(set(lista))


def check_rascunho():
    secao("4. Rascunhos pendentes (tag ⚠️ RASCUNHO)")
    achados = []
    for p in docs_vivos():
        for i, l in enumerate(ler(p).splitlines(), 1):
            if RX_RASCUNHO.search(l):
                achados.append(f"{rel(p)}:{i}")
    if achados:
        diga(VERM, f"{len(achados)} tag(s) RASCUNHO: " + ", ".join(achados[:8]))
    else:
        diga(OK, "nenhuma tag RASCUNHO nos docs vivos")


# ---------- 5. sessões ----------
def check_sessoes():
    secao("5. Sessões (_docs/sessoes/)")
    d = DOCS / "sessoes"
    if not d.is_dir():
        diga(VERM, "_docs/sessoes/ não existe")
        return
    mem = DOCS / "MEMORIA.md"
    presas = re.findall(r"(?m)^## Sessão (\d+) — ", ler(mem)) if mem.exists() else []
    for n in presas:
        diga(VERM, f"Sessão {n} está como bloco dentro do MEMORIA.md — vira arquivo em sessoes/ (o MEMORIA é só índice)")
    numeros = {}
    agora = time.time()
    for p in sorted(d.glob("*.md")):
        m = RX_SESSAO_ARQ.match(p.name)
        if not m:
            diga(VERM, f"{p.name}: nome fora do padrão Snnn-aaaa-mm-dd-slug.md")
            continue
        n = int(m.group(1))
        numeros.setdefault(n, []).append(p.name)
        if "**Resumo:**" not in ler(p):
            idade = (agora - p.stat().st_mtime) / 86400
            if idade > RESUMO_PRAZO_DIAS:
                diga(VERM, f"{p.name}: sem bloco Resumo há {idade:.0f} dias")
            else:
                diga(AMAR, f"{p.name}: ainda sem bloco Resumo (escrever no /fechar-sessao)")
    dups = {n: v for n, v in numeros.items() if len(v) > 1}
    for n, v in sorted(dups.items()):
        diga(VERM, f"Sessão {n} duplicada: {', '.join(v)}")
    if numeros and not dups:
        diga(OK, f"{len(numeros)} sessões, numeração única (última: {max(numeros)})")
    # índice desatualizado?
    if mem.exists() and numeros:
        indice = set(int(x) for x in re.findall(r"\[S(\d{3})\]\(sessoes/", ler(mem)))
        faltam = sorted(set(numeros) - indice)
        if faltam:
            diga(AMAR, f"índice do MEMORIA.md sem as sessões {faltam} — rodar com --regenerar")


# ---------- 6. ponteiros "Sessão N" ----------
def sessoes_conhecidas():
    conhecidas = set()
    for d in [DOCS / "sessoes"] + sorted((DOCS / "arquivo").glob("*/sessoes")):
        if d.is_dir():
            for p in d.glob("*.md"):
                m = RX_SESSAO_ARQ.match(p.name)
                if m:
                    conhecidas.add(int(m.group(1)))
    return conhecidas


def check_ponteiros_sessao():
    secao('6. Ponteiros "Sessão N" nos docs vivos')
    conhecidas = sessoes_conhecidas()
    if not conhecidas:
        diga(AMAR, "não achei nenhuma sessão em _docs/sessoes/")
        return
    alvos = [DOCS / n for n in ("CONTEXTO.md", "STATUS.md", "SCRIPTS-LOGIC.md", "CHANGELOG.md", "REGRAS_CONDUTA.md")
             if (DOCS / n).exists()]
    alvos += list((DOCS / "guias").glob("*.md")) + list((DOCS / "plans").glob("*.md"))
    ruins, total = [], 0
    for p in alvos:
        for m in RX_REF_SESSAO.finditer(ler(p)):
            a = int(m.group(1))
            b = int(m.group(2)) if m.group(2) else a
            if b < a or b - a > 80:
                b = a
            for n in range(a, b + 1):
                total += 1
                if n not in conhecidas:
                    ruins.append(f"{rel(p)}: Sessão {n}")
    if ruins:
        diga(VERM, f"{len(ruins)} referência(s) a sessão inexistente: " + "; ".join(sorted(set(ruins))[:8]))
    else:
        diga(OK, f"{total} referências, todas resolvem (sessões conhecidas: {min(conhecidas)}–{max(conhecidas)})")


# ---------- 7. ponteiros de caminho ----------
def expandir_chaves(s):
    m = re.search(r"\{([^{}]*)\}", s)
    if not m:
        return [s]
    saida = []
    for alt in m.group(1).split(","):
        saida += expandir_chaves(s[:m.start()] + alt + s[m.end():])
    return saida


def nomes_readme(readme):
    nomes = set()
    for m in re.finditer(r"`([^`]*\.(?:md|diff))`", readme):
        for n in expandir_chaves(m.group(1)):
            nomes.add(Path(n).name)
    return nomes


def arquivos_texto():
    for p in ROOT.rglob("*"):
        try:
            r = rel(p)
            if set(Path(r).parts) & PASTAS_FORA:
                continue
            if not p.is_file() or p.suffix.lower() not in EXT_TEXTO:
                continue
            if r.startswith("_docs/arquivo/") or r.startswith("_docs/sessoes/"):   # a história narra com os caminhos da época
                continue
            if p.stat().st_size > 2 * 1024 * 1024:
                continue
        except OSError:
            continue
        yield p


def check_ponteiros_caminho():
    secao("7. Ponteiros de caminho (_docs/plans/…, _docs/arquivo/…)")
    readme_p = DOCS / "plans" / "README.md"
    tabela = nomes_readme(ler(readme_p)) if readme_p.exists() else set()
    mortos, historicos, arq_mortos = {}, {}, {}
    for p in arquivos_texto():
        t = ler(p)
        for m in RX_PLAN.finditer(t):
            alvo = m.group(0)
            if (ROOT / alvo).exists():
                continue
            destino = historicos if Path(alvo).name in tabela else mortos
            destino.setdefault(alvo, set()).add(rel(p))
        for m in RX_ARQ.finditer(t):
            alvo = m.group(0)
            if not (ROOT / alvo).exists():
                arq_mortos.setdefault(alvo, set()).add(rel(p))
    if mortos:
        diga(VERM, f"{len(mortos)} plano(s) apontado(s) que não existem nem constam do plans/README.md: "
                   + "; ".join(f"{a} ← {', '.join(sorted(f)[:2])}" for a, f in sorted(mortos.items())[:6]))
    else:
        diga(OK, "todo ponteiro a plano inexistente consta da tabela histórica do plans/README.md")
    if historicos:
        n_arqs = len(set().union(*historicos.values()))
        diga(INFO, f"{len(historicos)} plano(s) arquivado(s) ainda apontado(s) em {n_arqs} arquivo(s) — "
                   "cobertos pela tabela do plans/README.md")
    if arq_mortos:
        diga(VERM, f"{len(arq_mortos)} caminho(s) _docs/arquivo/… inexistente(s): "
                   + "; ".join(f"{a} ← {', '.join(sorted(f)[:2])}" for a, f in sorted(arq_mortos.items())[:6]))
    else:
        diga(OK, "todo caminho _docs/arquivo/… citado existe")


# ---------- 8. versão × CHANGELOG × git × zip ----------
def git(*args):
    try:
        r = subprocess.run(["git", "-C", str(ROOT)] + list(args), capture_output=True, text=True, timeout=20)
        return r.returncode, r.stdout.strip()
    except (OSError, subprocess.SubprocessError):
        return 1, ""


def check_versao():
    secao("8. Versão: plugin × CHANGELOG × tag git × zip")
    main = ROOT / "files" / "wp-admin-toolkit.php"
    if not main.exists():
        diga(VERM, "files/wp-admin-toolkit.php não encontrado")
        return
    t = ler(main)
    hdr = re.search(r"(?m)^\s*\*\s*Version:\s*(\S+)", t)
    dfn = re.search(r"define\(\s*'WPAT_VERSION',\s*'([^']+)'", t)
    hdr, dfn = (hdr.group(1) if hdr else None), (dfn.group(1) if dfn else None)
    if hdr != dfn:
        diga(VERM, f"header Version ({hdr}) ≠ WPAT_VERSION ({dfn})")
        return
    diga(OK, f"plugin: {hdr} (header e define batem)")
    reais = entradas_changelog() or []
    ult = reais[0][0] if reais else None
    if ult != hdr:
        diga(VERM, f"entrada mais recente do CHANGELOG é [{ult}], o plugin diz {hdr}")
    else:
        diga(OK, f"CHANGELOG: entrada [{ult}] no topo")
    rc, _ = git("rev-parse", "-q", "--verify", f"refs/tags/v{hdr}")
    if rc != 0:
        diga(AMAR, f"tag v{hdr} não existe — release ainda não commitada/tagueada (skill versionamento)")
    else:
        rc, dif = git("diff", "--stat", f"v{hdr}", "--", "files")
        if dif:
            diga(INFO, f"files/ mudou depois da tag v{hdr} — trabalho para a próxima versão")
        else:
            diga(OK, f"tag v{hdr} existe e files/ bate com ela")
        z = ROOT / "dist" / f"wp-admin-toolkit-{hdr}.zip"
        if z.exists():
            diga(OK, f"zip: {rel(z)} ({kb(z.stat().st_size)})")
        else:
            diga(AMAR, f"zip ausente: rode `bash _docs/empacotar.sh {hdr}`")
    rc, st = git("status", "--porcelain")
    if rc == 0:
        n = len([l for l in st.splitlines() if l.strip()])
        diga(INFO, f"git: {n} arquivo(s) com mudança não commitada" if n else "git: árvore limpa")


# ---------- 9. telemetria ----------
def check_telemetria():
    secao("9. Telemetria de leitura")
    camada1 = [DOCS / n for n in ("STATUS.md", "CONTEXTO.md", "MEMORIA.md", "REGRAS_CONDUTA.md")]
    b1 = sum(p.stat().st_size for p in camada1 if p.exists())
    mapa = DOCS / "SCRIPTS-LOGIC.md"
    b_mapa = mapa.stat().st_size if mapa.exists() else 0
    diga(INFO, f"camada 1 do /contexto (STATUS + CONTEXTO + MEMORIA + REGRAS): {kb(b1)} ≈ {int(b1 / 4000)} mil tokens")
    diga(INFO, f"com o mapa inteiro (SCRIPTS-LOGIC): {kb(b1 + b_mapa)} ≈ {int((b1 + b_mapa) / 4000)} mil tokens")
    rx = re.compile(r"\b\d{2}/\d{2}/20\d{2}\b")
    for p in [DOCS / "CONTEXTO.md"] + sorted((DOCS / "guias").glob("GUIA-*.md")):
        if p.exists():
            n = len(rx.findall(ler(p)))
            diga(INFO if n == 0 else AMAR,
                 f"{rel(p)}: {n} datas (data fora de sessão/CHANGELOG/STATUS é candidata a história na casa errada)")


# ---------- --regenerar ----------
def regenerar_indice():
    d = DOCS / "sessoes"
    if not d.is_dir():
        print(f"\n{VERM} --regenerar: _docs/sessoes/ não existe.")
        return
    itens = []
    for p in sorted(d.glob("*.md"), reverse=True):
        m = RX_SESSAO_ARQ.match(p.name)
        if not m:
            continue
        n, data = int(m.group(1)), m.group(2)
        t = ler(p)
        h1 = next((l[2:].strip() for l in t.splitlines() if l.startswith("# ")), p.stem)
        titulo = re.sub(r"^Sess[ãa]o\s+(\d+|Inicial)\s*[—–-]\s*", "", h1)
        titulo = re.sub(r"^\d{2}(?:[–-]\d{2})?/\d{2}/\d{4}\s*[—–-]\s*", "", titulo)
        dd = f"{data[8:10]}/{data[5:7]}/{data[0:4]}"
        if len(titulo) > 90:
            titulo = titulo[:88].rstrip() + "…"
        itens.append(f"- **Sessão {n}** · {dd} · {titulo} → [S{n:03d}](sessoes/{p.name})")
    bloco = "\n".join(
        [MARCA_INI,
         f"<!-- gerado por `python3 _docs/docs-check.py --regenerar` em {time.strftime('%d/%m/%Y')} — não editar à mão -->"]
        + itens + [MARCA_FIM])
    p = DOCS / "MEMORIA.md"
    t = ler(p) if p.exists() else "# Memória do Projeto — índice de sessões\n\n"
    if MARCA_INI in t and MARCA_FIM in t:
        t = t[:t.index(MARCA_INI)] + bloco + t[t.index(MARCA_FIM) + len(MARCA_FIM):]
    else:
        t = t.rstrip() + "\n\n" + bloco + "\n"
    p.write_text(t, encoding="utf-8")
    print(f"\n{OK} índice regenerado: {len(itens)} sessões em {rel(p)}")


def main(argv):
    print(f"docs-check · {ROOT.name} · {time.strftime('%d/%m/%Y %H:%M')}")
    if "--regenerar" in argv:
        regenerar_indice()
    check_orcamentos()
    check_mapa()
    check_changelog()
    check_rascunho()
    check_sessoes()
    check_ponteiros_sessao()
    check_ponteiros_caminho()
    check_versao()
    check_telemetria()
    aviso = "" if contagem[VERM] == 0 else " — vermelho: não fechar sessão nem versionar sem o owner aceitar"
    print(f"\nResultado: {contagem[VERM]} {VERM} · {contagem[AMAR]} {AMAR}{aviso}")
    return 1 if contagem[VERM] else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
