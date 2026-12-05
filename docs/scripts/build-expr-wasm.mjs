// Builds the Expr engine of the playground (lib/Expr/cmd/expr-wasm) as WebAssembly into public/expr-playground/,
// together with Go's wasm_exec.js and precompressed copies (Caddy serves them with `file_server precompressed`).
//
// The module is built from the checked out sources, so the playground always has the same version of Expr and the
// same functions as the API. Go comes with the docs image (docker/docs/Dockerfile); lib/Expr is mounted next to
// /docs, so `../lib/Expr` resolves the same way in the container and in a plain checkout. The output is not
// committed; the build is skipped when the sources did not change since the last one.

import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { existsSync, mkdirSync, readdirSync, readFileSync, statSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, relative, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import zlib from "node:zlib";

const docsRoot = resolve(dirname(fileURLToPath(import.meta.url)), "..");
const source = resolve(docsRoot, "../lib/Expr");
const output = join(docsRoot, "public/expr-playground");
const stampFile = join(output, ".build-stamp");

if (!existsSync(join(source, "go.mod"))) {
  console.error(
    `build-expr-wasm: ${source} not found. The playground needs the Go module lib/Expr next to the docs; mount it at ` +
      "/lib/Expr when building in a container (see tools/docker-compose.yml).",
  );
  process.exit(1);
}

function sourceFiles(directory) {
  return readdirSync(directory).flatMap((name) => {
    const path = join(directory, name);
    if (statSync(path).isDirectory()) {
      // the FrankenPHP extension is not part of the WebAssembly module
      return name === "extension" ? [] : sourceFiles(path);
    }
    return /\.go$|^go\.(mod|sum)$/.test(name) && !name.endsWith("_test.go") ? [path] : [];
  });
}

const env = {
  ...process.env,
  GOOS: "js",
  GOARCH: "wasm",
  GOTOOLCHAIN: "local",
  GOFLAGS: "-mod=readonly",
  GOCACHE: process.env.GOCACHE ?? join(tmpdir(), "go-build-cache"),
  GOMODCACHE: process.env.GOMODCACHE ?? join(tmpdir(), "go-mod-cache"),
};

let goVersion;
try {
  goVersion = execFileSync("go", ["version"], { encoding: "utf8", env }).trim();
} catch {
  console.error("build-expr-wasm: Go is not installed. Build the docs in the docs container, which has Go.");
  process.exit(1);
}

const hash = createHash("sha256").update(goVersion);
for (const file of sourceFiles(source).sort()) {
  hash.update(relative(source, file)).update(readFileSync(file));
}
const stamp = hash.digest("hex");
const artifacts = ["expr.wasm", "wasm_exec.js"];
// only the module is precompressed: @playform/compress minifies JavaScript files in dist/ after this script ran, so a
// precompressed wasm_exec.js would differ from the served one; Caddy compresses that small file on the fly
if (
  existsSync(stampFile) &&
  readFileSync(stampFile, "utf8") === stamp &&
  artifacts.every((name) => existsSync(join(output, name)))
) {
  console.log("build-expr-wasm: up to date");
  process.exit(0);
}

mkdirSync(output, { recursive: true });
const started = Date.now();
execFileSync(
  "go",
  ["build", "-trimpath", "-ldflags=-s -w", "-o", join(output, "expr.wasm"), "./cmd/expr-wasm"],
  { cwd: source, env, stdio: "inherit" },
);
const goroot = execFileSync("go", ["env", "GOROOT"], { encoding: "utf8", env }).trim();
writeFileSync(join(output, "wasm_exec.js"), readFileSync(join(goroot, "lib/wasm/wasm_exec.js")));

// precompressed copies, served by Caddy instead of compressing the 15 MB module on every request
for (const name of ["expr.wasm"]) {
  const content = readFileSync(join(output, name));
  writeFileSync(
    join(output, `${name}.br`),
    zlib.brotliCompressSync(content, {
      params: {
        [zlib.constants.BROTLI_PARAM_QUALITY]: 11,
        [zlib.constants.BROTLI_PARAM_SIZE_HINT]: content.length,
      },
    }),
  );
  writeFileSync(join(output, `${name}.gz`), zlib.gzipSync(content, { level: 9 }));
  if (typeof zlib.zstdCompressSync === "function") {
    writeFileSync(
      join(output, `${name}.zst`),
      zlib.zstdCompressSync(content, { params: { [zlib.constants.ZSTD_c_compressionLevel]: 19 } }),
    );
  }
}
writeFileSync(stampFile, stamp);

const size = (name) => `${(statSync(join(output, name)).size / 1024 / 1024).toFixed(1)} MB`;
console.log(
  `build-expr-wasm: built expr.wasm (${size("expr.wasm")}, brotli ${size("expr.wasm.br")}) in ` +
    `${((Date.now() - started) / 1000).toFixed(1)} s`,
);
