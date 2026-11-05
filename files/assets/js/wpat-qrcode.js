/**
 * WP Admin Toolkit — gerador de QR Code (ISO/IEC 18004), sem dependências.
 *
 * Escopo deliberadamente pequeno: só o que o 2FA precisa para desenhar uma URI
 * otpauth:// — modo byte (UTF-8), nível de correção M, versões 1 a 10 (até 213
 * bytes). O servidor já limita issuer/conta para a URI caber na versão 10.
 *
 * Por que escrever o próprio gerador: o projeto não usa bibliotecas de terceiros
 * e um QR do segredo TOTP NUNCA pode ser gerado por serviço externo (o segredo
 * vazaria para quem gera a imagem). Tudo roda no navegador do usuário.
 *
 * API:
 *   wpatQR.encode(text)                         → { version, size, mask, modules[][] (bool) }
 *   wpatQR.toCanvas(canvas, text, {scale, margin, dark, light})
 *   wpatQR.toSvg(text, {scale, margin, dark, light})  → string <svg>
 * Margem padrão = 4 módulos (zona de silêncio exigida pela norma).
 *
 * Convenção interna: matriz indexada [linha][coluna].
 */
(function (root) {
    'use strict';

    // ============================================================
    // GF(256) — polinômio primitivo x^8 + x^4 + x^3 + x^2 + 1 (0x11D), α = 2
    // ============================================================

    var EXP = new Array(512);
    var LOG = new Array(256);
    (function buildTables() {
        var x = 1;
        for (var i = 0; i < 255; i++) {
            EXP[i] = x;
            LOG[x] = i;
            x <<= 1;
            if (x & 0x100) {
                x ^= 0x11D;
            }
        }
        // Tabela dobrada: evita o "% 255" na multiplicação.
        for (var j = 255; j < 512; j++) {
            EXP[j] = EXP[j - 255];
        }
    })();

    function gfMul(a, b) {
        if (a === 0 || b === 0) {
            return 0;
        }
        return EXP[LOG[a] + LOG[b]];
    }

    var generatorCache = {};

    /**
     * Polinômio gerador de grau n: (x - α^0)(x - α^1)...(x - α^(n-1)).
     * Coeficientes do maior grau para o menor; o primeiro é sempre 1.
     */
    function rsGenerator(n) {
        if (generatorCache[n]) {
            return generatorCache[n];
        }
        var poly = [1];
        for (var i = 0; i < n; i++) {
            var next = new Array(poly.length + 1);
            for (var k = 0; k < next.length; k++) {
                next[k] = 0;
            }
            for (var j = 0; j < poly.length; j++) {
                next[j] ^= poly[j];
                next[j + 1] ^= gfMul(poly[j], EXP[i]);
            }
            poly = next;
        }
        generatorCache[n] = poly;
        return poly;
    }

    /** Resto de data(x)·x^n ÷ g(x) = os n bytes de correção do bloco. */
    function rsEncode(data, n) {
        var gen = rsGenerator(n);
        var rem = new Array(n);
        var i;
        for (i = 0; i < n; i++) {
            rem[i] = 0;
        }
        for (i = 0; i < data.length; i++) {
            var factor = data[i] ^ rem[0];
            rem.shift();
            rem.push(0);
            if (factor !== 0) {
                for (var j = 0; j < n; j++) {
                    rem[j] ^= gfMul(gen[j + 1], factor);
                }
            }
        }
        return rem;
    }

    // ============================================================
    // Tabelas da norma (nível M, versões 1–10)
    // ============================================================

    // versão: [bytes de correção por bloco, [[nº de blocos, bytes de dados por bloco], ...]]
    var EC_M = {
        1:  [10, [[1, 16]]],
        2:  [16, [[1, 28]]],
        3:  [26, [[1, 44]]],
        4:  [18, [[2, 32]]],
        5:  [24, [[2, 43]]],
        6:  [16, [[4, 27]]],
        7:  [18, [[4, 31]]],
        8:  [22, [[2, 38], [2, 39]]],
        9:  [22, [[3, 36], [2, 37]]],
        10: [26, [[4, 43], [1, 44]]]
    };

    // Centros dos padrões de alinhamento (linha e coluna usam a mesma lista).
    var ALIGN = {
        1: [], 2: [6, 18], 3: [6, 22], 4: [6, 26], 5: [6, 30], 6: [6, 34],
        7: [6, 22, 38], 8: [6, 24, 42], 9: [6, 26, 46], 10: [6, 28, 50]
    };

    var MAX_VERSION = 10;
    var EC_LEVEL_BITS_M = 0; // L=01, M=00, Q=11, H=10

    function dataCapacityBytes(version) {
        var groups = EC_M[version][1];
        var total = 0;
        for (var i = 0; i < groups.length; i++) {
            total += groups[i][0] * groups[i][1];
        }
        return total;
    }

    // Campo "quantidade de caracteres" do modo byte: 8 bits até a v9, 16 a partir da v10.
    function countBits(version) {
        return version <= 9 ? 8 : 16;
    }

    // ============================================================
    // Texto → bytes UTF-8
    // ============================================================

    function utf8Bytes(text) {
        text = String(text);
        if (typeof TextEncoder !== 'undefined') {
            return Array.prototype.slice.call(new TextEncoder().encode(text));
        }
        // Fallback para navegadores muito antigos.
        var bin = unescape(encodeURIComponent(text));
        var out = [];
        for (var i = 0; i < bin.length; i++) {
            out.push(bin.charCodeAt(i));
        }
        return out;
    }

    // ============================================================
    // Fluxo de bits → codewords (dados + correção, intercalados)
    // ============================================================

    function BitBuffer() {
        this.bits = [];
    }
    BitBuffer.prototype.put = function (value, length) {
        for (var i = length - 1; i >= 0; i--) {
            this.bits.push((value >>> i) & 1);
        }
    };

    function chooseVersion(byteLength) {
        for (var v = 1; v <= MAX_VERSION; v++) {
            var needed = 4 + countBits(v) + byteLength * 8;
            if (needed <= dataCapacityBytes(v) * 8) {
                return v;
            }
        }
        return 0;
    }

    function buildDataCodewords(bytes, version) {
        var capacityBits = dataCapacityBytes(version) * 8;
        var bb = new BitBuffer();
        bb.put(4, 4); // modo byte = 0100
        bb.put(bytes.length, countBits(version));
        for (var i = 0; i < bytes.length; i++) {
            bb.put(bytes[i], 8);
        }
        // Terminador (até 4 zeros) e alinhamento ao byte.
        bb.put(0, Math.min(4, capacityBits - bb.bits.length));
        while (bb.bits.length % 8 !== 0) {
            bb.bits.push(0);
        }
        // Bytes de preenchimento alternados 11101100 / 00010001.
        var pad = [0xEC, 0x11];
        for (var p = 0; bb.bits.length < capacityBits; p++) {
            bb.put(pad[p % 2], 8);
        }
        var codewords = [];
        for (var b = 0; b < bb.bits.length; b += 8) {
            var byte = 0;
            for (var k = 0; k < 8; k++) {
                byte = (byte << 1) | bb.bits[b + k];
            }
            codewords.push(byte);
        }
        return codewords;
    }

    function interleave(dataCodewords, version) {
        var ecLen = EC_M[version][0];
        var groups = EC_M[version][1];
        var blocks = [];
        var offset = 0;
        var maxData = 0;
        for (var g = 0; g < groups.length; g++) {
            for (var n = 0; n < groups[g][0]; n++) {
                var data = dataCodewords.slice(offset, offset + groups[g][1]);
                offset += groups[g][1];
                blocks.push({ data: data, ec: rsEncode(data, ecLen) });
                maxData = Math.max(maxData, data.length);
            }
        }
        var out = [];
        var i, b;
        // Dados: byte i de cada bloco, em ordem (blocos curtos simplesmente acabam antes).
        for (i = 0; i < maxData; i++) {
            for (b = 0; b < blocks.length; b++) {
                if (i < blocks[b].data.length) {
                    out.push(blocks[b].data[i]);
                }
            }
        }
        // Correção: todos os blocos têm o mesmo tamanho de EC.
        for (i = 0; i < ecLen; i++) {
            for (b = 0; b < blocks.length; b++) {
                out.push(blocks[b].ec[i]);
            }
        }
        return out;
    }

    // ============================================================
    // Matriz: padrões fixos
    // ============================================================

    function makeGrid(size, value) {
        var grid = new Array(size);
        for (var r = 0; r < size; r++) {
            grid[r] = new Array(size);
            for (var c = 0; c < size; c++) {
                grid[r][c] = value;
            }
        }
        return grid;
    }

    function Matrix(version) {
        this.version = version;
        this.size = 17 + 4 * version;
        this.modules = makeGrid(this.size, false);
        this.reserved = makeGrid(this.size, false); // true = módulo de função (não recebe dados nem máscara)
    }

    Matrix.prototype.setFn = function (row, col, dark) {
        this.modules[row][col] = !!dark;
        this.reserved[row][col] = true;
    };

    /** Localizador 7x7 com o separador claro em volta (o que cair fora da matriz é ignorado). */
    Matrix.prototype.drawFinder = function (top, left) {
        for (var dr = -1; dr <= 7; dr++) {
            for (var dc = -1; dc <= 7; dc++) {
                var r = top + dr;
                var c = left + dc;
                if (r < 0 || c < 0 || r >= this.size || c >= this.size) {
                    continue;
                }
                var inside = dr >= 0 && dr <= 6 && dc >= 0 && dc <= 6;
                var ring = dr === 0 || dr === 6 || dc === 0 || dc === 6;
                var core = dr >= 2 && dr <= 4 && dc >= 2 && dc <= 4;
                this.setFn(r, c, inside && (ring || core));
            }
        }
    };

    Matrix.prototype.drawAlignment = function (centerRow, centerCol) {
        for (var dr = -2; dr <= 2; dr++) {
            for (var dc = -2; dc <= 2; dc++) {
                var dist = Math.max(Math.abs(dr), Math.abs(dc));
                this.setFn(centerRow + dr, centerCol + dc, dist !== 1);
            }
        }
    };

    Matrix.prototype.drawFunctionPatterns = function () {
        var size = this.size;
        var i;

        // Temporização: linha 6 e coluna 6, escuro nas posições pares.
        for (i = 0; i < size; i++) {
            this.setFn(6, i, i % 2 === 0);
            this.setFn(i, 6, i % 2 === 0);
        }

        // Localizadores por cima da temporização (cantos sup.-esq., sup.-dir., inf.-esq.).
        this.drawFinder(0, 0);
        this.drawFinder(0, size - 7);
        this.drawFinder(size - 7, 0);

        // Alinhamento: todas as combinações de centros, menos as que colidem com localizadores.
        var centers = ALIGN[this.version];
        var last = centers.length - 1;
        for (var a = 0; a < centers.length; a++) {
            for (var b = 0; b < centers.length; b++) {
                var collides = (a === 0 && b === 0) || (a === 0 && b === last) || (a === last && b === 0);
                if (!collides) {
                    this.drawAlignment(centers[a], centers[b]);
                }
            }
        }

        // Reserva as áreas de formato (valor real é gravado por máscara) e de versão.
        this.drawFormatBits(0);
        this.drawVersionBits();
    };

    // ============================================================
    // Formato (BCH 15,5) e versão (BCH 18,6)
    // ============================================================

    function formatBits(mask) {
        var data = (EC_LEVEL_BITS_M << 3) | mask;
        var rem = data;
        for (var i = 0; i < 10; i++) {
            rem = (rem << 1) ^ (((rem >>> 9) & 1) * 0x537);
        }
        return ((data << 10) | (rem & 0x3FF)) ^ 0x5412;
    }

    function versionBits(version) {
        var rem = version;
        for (var i = 0; i < 12; i++) {
            rem = (rem << 1) ^ (((rem >>> 11) & 1) * 0x1F25);
        }
        return (version << 12) | (rem & 0xFFF);
    }

    function bitAt(value, index) {
        return ((value >>> index) & 1) === 1;
    }

    Matrix.prototype.drawFormatBits = function (mask) {
        var size = this.size;
        var bits = formatBits(mask);
        var i;
        // Cópia 1, em volta do localizador superior-esquerdo. Bit 0 = menos significativo.
        for (i = 0; i <= 5; i++) {
            this.setFn(i, 8, bitAt(bits, i));
        }
        this.setFn(7, 8, bitAt(bits, 6));
        this.setFn(8, 8, bitAt(bits, 7));
        this.setFn(8, 7, bitAt(bits, 8));
        for (i = 9; i < 15; i++) {
            this.setFn(8, 14 - i, bitAt(bits, i));
        }
        // Cópia 2, dividida entre o canto superior-direito e o inferior-esquerdo.
        for (i = 0; i < 8; i++) {
            this.setFn(8, size - 1 - i, bitAt(bits, i));
        }
        for (i = 8; i < 15; i++) {
            this.setFn(size - 15 + i, 8, bitAt(bits, i));
        }
        // Módulo escuro fixo (sempre escuro, em toda versão).
        this.setFn(size - 8, 8, true);
    };

    Matrix.prototype.drawVersionBits = function () {
        if (this.version < 7) {
            return;
        }
        var size = this.size;
        var bits = versionBits(this.version);
        for (var i = 0; i < 18; i++) {
            var dark = bitAt(bits, i);
            var a = size - 11 + (i % 3);
            var b = Math.floor(i / 3);
            this.setFn(b, a, dark); // bloco superior-direito (6 linhas x 3 colunas)
            this.setFn(a, b, dark); // bloco inferior-esquerdo (transposto)
        }
    };

    // ============================================================
    // Dados em zigue-zague + máscaras
    // ============================================================

    Matrix.prototype.placeData = function (codewords) {
        var size = this.size;
        var totalBits = codewords.length * 8;
        var bitIndex = 0;
        var upward = true;
        for (var right = size - 1; right >= 1; right -= 2) {
            if (right === 6) {
                right = 5; // pula a coluna de temporização vertical
            }
            for (var step = 0; step < size; step++) {
                var row = upward ? size - 1 - step : step;
                for (var k = 0; k < 2; k++) {
                    var col = right - k;
                    if (this.reserved[row][col]) {
                        continue;
                    }
                    var dark = false;
                    if (bitIndex < totalBits) {
                        dark = bitAt(codewords[bitIndex >>> 3], 7 - (bitIndex & 7));
                    }
                    // Depois dos codewords sobram os "bits de resto" (v2–v6): ficam 0 e
                    // recebem máscara como qualquer módulo de dados.
                    this.modules[row][col] = dark;
                    bitIndex++;
                }
            }
            upward = !upward;
        }
    };

    function maskHit(mask, r, c) {
        switch (mask) {
            case 0: return (r + c) % 2 === 0;
            case 1: return r % 2 === 0;
            case 2: return c % 3 === 0;
            case 3: return (r + c) % 3 === 0;
            case 4: return (Math.floor(r / 2) + Math.floor(c / 3)) % 2 === 0;
            case 5: return ((r * c) % 2) + ((r * c) % 3) === 0;
            case 6: return (((r * c) % 2) + ((r * c) % 3)) % 2 === 0;
            case 7: return (((r + c) % 2) + ((r * c) % 3)) % 2 === 0;
        }
        return false;
    }

    /** XOR é involutivo: aplicar a mesma máscara de novo desfaz. */
    Matrix.prototype.applyMask = function (mask) {
        for (var r = 0; r < this.size; r++) {
            for (var c = 0; c < this.size; c++) {
                if (!this.reserved[r][c] && maskHit(mask, r, c)) {
                    this.modules[r][c] = !this.modules[r][c];
                }
            }
        }
    };

    // ============================================================
    // Pontuação de penalidade (regras N1–N4 da norma)
    // ============================================================

    var FINDER_LIKE_A = [1, 0, 1, 1, 1, 0, 1, 0, 0, 0, 0];
    var FINDER_LIKE_B = [0, 0, 0, 0, 1, 0, 1, 1, 1, 0, 1];

    function lineMatches(get, start, pattern) {
        for (var i = 0; i < pattern.length; i++) {
            if ((get(start + i) ? 1 : 0) !== pattern[i]) {
                return false;
            }
        }
        return true;
    }

    function linePenalty(get, size) {
        var score = 0;
        // N1: sequências de 5+ módulos da mesma cor → 3 + (comprimento - 5).
        var runColor = get(0);
        var runLength = 1;
        for (var i = 1; i < size; i++) {
            var color = get(i);
            if (color === runColor) {
                runLength++;
            } else {
                if (runLength >= 5) {
                    score += 3 + (runLength - 5);
                }
                runColor = color;
                runLength = 1;
            }
        }
        if (runLength >= 5) {
            score += 3 + (runLength - 5);
        }
        // N3: padrão parecido com localizador (1:1:3:1:1 com 4 claros de um lado) → 40.
        for (var s = 0; s + 11 <= size; s++) {
            if (lineMatches(get, s, FINDER_LIKE_A) || lineMatches(get, s, FINDER_LIKE_B)) {
                score += 40;
            }
        }
        return score;
    }

    Matrix.prototype.penalty = function () {
        var size = this.size;
        var m = this.modules;
        var score = 0;
        var r, c;

        for (r = 0; r < size; r++) {
            (function (row) {
                score += linePenalty(function (i) { return m[row][i]; }, size);
            })(r);
        }
        for (c = 0; c < size; c++) {
            (function (col) {
                score += linePenalty(function (i) { return m[i][col]; }, size);
            })(c);
        }

        // N2: blocos 2x2 da mesma cor → 3 cada.
        for (r = 0; r < size - 1; r++) {
            for (c = 0; c < size - 1; c++) {
                var v = m[r][c];
                if (v === m[r][c + 1] && v === m[r + 1][c] && v === m[r + 1][c + 1]) {
                    score += 3;
                }
            }
        }

        // N4: proporção de escuros — 10 pontos a cada 5% de desvio dos 50%.
        var dark = 0;
        for (r = 0; r < size; r++) {
            for (c = 0; c < size; c++) {
                if (m[r][c]) {
                    dark++;
                }
            }
        }
        var percent = (dark * 100) / (size * size);
        score += Math.floor(Math.abs(percent - 50) / 5) * 10;

        return score;
    };

    // ============================================================
    // API
    // ============================================================

    function encode(text, options) {
        options = options || {};
        var bytes = utf8Bytes(text);
        var version = chooseVersion(bytes.length);
        if (!version) {
            throw new Error('wpatQR: texto longo demais (' + bytes.length + ' bytes; máximo 213 na versão 10-M).');
        }
        var codewords = interleave(buildDataCodewords(bytes, version), version);

        var base = new Matrix(version);
        base.drawFunctionPatterns();
        base.placeData(codewords);

        // Testa as 8 máscaras e fica com a de menor penalidade (ou a forçada, p/ testes).
        var forced = (typeof options.mask === 'number' && options.mask >= 0 && options.mask <= 7) ? options.mask : -1;
        var bestMask = 0;
        var bestScore = Infinity;
        for (var mask = 0; mask < 8; mask++) {
            if (forced !== -1 && mask !== forced) {
                continue;
            }
            base.applyMask(mask);
            base.drawFormatBits(mask);
            var score = base.penalty();
            if (score < bestScore) {
                bestScore = score;
                bestMask = mask;
            }
            base.applyMask(mask); // desfaz
        }
        base.applyMask(bestMask);
        base.drawFormatBits(bestMask);

        return {
            version: version,
            size: base.size,
            mask: bestMask,
            modules: base.modules
        };
    }

    function normalizeOptions(options) {
        options = options || {};
        var scale = parseInt(options.scale, 10);
        var margin = parseInt(options.margin, 10);
        return {
            scale: scale > 0 ? scale : 4,
            margin: (margin >= 0 && !isNaN(margin)) ? margin : 4,
            dark: typeof options.dark === 'string' ? options.dark : '#000000',
            light: typeof options.light === 'string' ? options.light : '#ffffff'
        };
    }

    function toCanvas(canvas, text, options) {
        var opts = normalizeOptions(options);
        var qr = encode(text);
        var dim = (qr.size + opts.margin * 2) * opts.scale;
        canvas.width = dim;
        canvas.height = dim;
        var ctx = canvas.getContext('2d');
        ctx.fillStyle = opts.light;
        ctx.fillRect(0, 0, dim, dim);
        ctx.fillStyle = opts.dark;
        for (var r = 0; r < qr.size; r++) {
            for (var c = 0; c < qr.size; c++) {
                if (qr.modules[r][c]) {
                    ctx.fillRect((c + opts.margin) * opts.scale, (r + opts.margin) * opts.scale, opts.scale, opts.scale);
                }
            }
        }
        return qr;
    }

    function toSvg(text, options) {
        var opts = normalizeOptions(options);
        var qr = encode(text);
        var units = qr.size + opts.margin * 2;
        var px = units * opts.scale;
        var path = [];
        for (var r = 0; r < qr.size; r++) {
            for (var c = 0; c < qr.size; c++) {
                if (qr.modules[r][c]) {
                    path.push('M' + (c + opts.margin) + ' ' + (r + opts.margin) + 'h1v1h-1z');
                }
            }
        }
        // Cores entram em atributo: só aceita #hex para não abrir brecha de injeção.
        var dark = /^#[0-9a-f]{3,8}$/i.test(opts.dark) ? opts.dark : '#000000';
        var light = /^#[0-9a-f]{3,8}$/i.test(opts.light) ? opts.light : '#ffffff';
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + units + ' ' + units + '" width="' + px + '" height="' + px +
            '" shape-rendering="crispEdges" role="img" aria-label="QR code">' +
            '<rect width="' + units + '" height="' + units + '" fill="' + light + '"/>' +
            '<path d="' + path.join('') + '" fill="' + dark + '"/></svg>';
    }

    var api = {
        encode: encode,
        toCanvas: toCanvas,
        toSvg: toSvg,
        maxBytes: function () {
            return dataCapacityBytes(MAX_VERSION) - Math.ceil((4 + countBits(MAX_VERSION)) / 8);
        },
        // Exposto só para o harness de testes.
        _internal: {
            rsEncode: rsEncode,
            rsGenerator: rsGenerator,
            gfMul: gfMul,
            formatBits: formatBits,
            versionBits: versionBits,
            chooseVersion: chooseVersion,
            dataCapacityBytes: dataCapacityBytes,
            buildDataCodewords: buildDataCodewords,
            interleave: interleave,
            utf8Bytes: utf8Bytes,
            EC_M: EC_M,
            ALIGN: ALIGN
        }
    };

    root.wpatQR = api;
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
})(typeof window !== 'undefined' ? window : this);
