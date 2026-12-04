#!/usr/bin/env bash
set -euo pipefail

profile="${FPM_POOL_PROFILE:-strict-1}"
template="${FPM_POOL_TEMPLATE:-/usr/local/etc/php-fpm.d/fpm-pool.conf.tmpl}"
effective_conf="${FPM_EFFECTIVE_CONF:-/tmp/fpm-pool-effective.conf}"

if [ ! -f "$template" ]; then
  echo "Missing FPM pool template: $template" >&2
  exit 78
fi

export FPM_PID_FILE="${FPM_PID_FILE:-/run/php-fpm/php-fpm.pid}"
export FPM_ERROR_LOG="${FPM_ERROR_LOG:-/proc/self/fd/2}"
export FPM_LISTEN="${FPM_LISTEN:-/run/php-fpm/www.sock}"
export FPM_MAX_CHILDREN="${FPM_MAX_CHILDREN:-${FLEXCRM_FPM_MAX_CHILDREN:-16}}"

if [ "$FPM_MAX_CHILDREN" -eq 1 ]; then
  export FPM_START_SERVERS="${FPM_START_SERVERS:-1}"
  export FPM_MIN_SPARE_SERVERS="${FPM_MIN_SPARE_SERVERS:-1}"
  export FPM_MAX_SPARE_SERVERS="${FPM_MAX_SPARE_SERVERS:-1}"
else
  export FPM_START_SERVERS="${FPM_START_SERVERS:-4}"
  export FPM_MIN_SPARE_SERVERS="${FPM_MIN_SPARE_SERVERS:-2}"
  export FPM_MAX_SPARE_SERVERS="${FPM_MAX_SPARE_SERVERS:-8}"
fi

case "$profile" in
  strict-1)
    export FPM_EFFECTIVE_MAX_REQUESTS=1
    ;;
  qualified-reuse)
    receipt="${FPM_QUALIFICATION_RECEIPT:-/etc/flexcrm/fpm-qualification.json}"
    test -f "$receipt" || { echo "Missing Stage B qualification receipt: $receipt" >&2; exit 78; }
    if command -v jq >/dev/null 2>&1; then
      jq -e '
        .stage_a.passed == true
        and .stage_b.passed == true
        and .stage_b.poisoned_pid_terminated == true
        and .stage_b.master_pid_preserved == true
        and .stage_b.post_poison_effect_count == 0
        and .stage_b.pm_max_children == 1
      ' "$receipt" >/dev/null || { echo "Invalid Stage B qualification receipt: $receipt" >&2; exit 78; }
    fi
    php -r '
      $receiptPath = $argv[1];
      $templatePath = $argv[2];
      $raw = @file_get_contents($receiptPath);
      if (!is_string($raw) || $raw === "") {
          fwrite(STDERR, "Unreadable qualification receipt: {$receiptPath}\n");
          exit(78);
      }
      $doc = json_decode($raw, true);
      if (!is_array($doc)) {
          fwrite(STDERR, "Malformed JSON in qualification receipt: {$receiptPath}\n");
          exit(78);
      }
      $stageA = $doc["stage_a"] ?? null;
      $stageB = $doc["stage_b"] ?? null;
      if (
          !is_array($stageA) || ($stageA["passed"] ?? false) !== true
          || !is_array($stageB)
          || ($stageB["passed"] ?? false) !== true
          || ($stageB["poisoned_pid_terminated"] ?? false) !== true
          || ($stageB["master_pid_preserved"] ?? false) !== true
          || ($stageB["post_poison_effect_count"] ?? -1) !== 0
          || ($stageB["pm_max_children"] ?? 0) !== 1
      ) {
          fwrite(STDERR, "Stage A/B qualification evidence incomplete in {$receiptPath}\n");
          exit(78);
      }
      $stageBMaxReq = $stageB["effective_pm_max_requests"] ?? null;
      if (!is_int($stageBMaxReq) || $stageBMaxReq < 950 || $stageBMaxReq > 1050) {
          fwrite(STDERR, "Stage B effective_pm_max_requests out of [950..1050] in {$receiptPath}\n");
          exit(78);
      }
      if (($doc["effective_pm_max_requests"] ?? null) !== $stageBMaxReq) {
          fwrite(STDERR, "Top-level effective_pm_max_requests mismatch against stage_b.effective_pm_max_requests in {$receiptPath}\n");
          exit(78);
      }
      foreach (["platform", "image_digest", "axiomasoft_tenant_ref", "pool_template_sha256", "host_primitive"] as $field) {
          if (!is_string($doc[$field] ?? null) || trim($doc[$field]) === "") {
              fwrite(STDERR, "Missing binding field {$field} in {$receiptPath}\n");
              exit(78);
          }
      }
      if (preg_match("/\\Asha256:[0-9a-f]{64}\\z/", $doc["image_digest"]) !== 1
          || hash_equals("sha256:" . str_repeat("0", 64), $doc["image_digest"])) {
          fwrite(STDERR, "Invalid or zero image_digest in {$receiptPath}\n");
          exit(78);
      }
      $actualPoolSha = hash_file("sha256", $templatePath);
      if (!is_string($actualPoolSha) || !hash_equals($actualPoolSha, $doc["pool_template_sha256"])) {
          fwrite(STDERR, "pool_template_sha256 mismatch against {$templatePath}\n");
          exit(78);
      }
      $arch = match (php_uname("m")) {
          "x86_64", "amd64" => "amd64",
          "aarch64", "arm64" => "arm64",
          default => php_uname("m"),
      };
      $detectedPlatform = strtolower(PHP_OS_FAMILY === "Linux" ? "linux" : PHP_OS_FAMILY) . "/" . $arch;
      $expectedPlatform = getenv("FPM_EXPECTED_PLATFORM");
      $platformToCheck = (is_string($expectedPlatform) && $expectedPlatform !== "") ? $expectedPlatform : $detectedPlatform;
      if (!hash_equals($platformToCheck, $doc["platform"])) {
          fwrite(STDERR, "platform mismatch: expected {$platformToCheck}, receipt has {$doc["platform"]}\n");
          exit(78);
      }
      $expectedPrimitive = getenv("FPM_EXPECTED_HOST_PRIMITIVE");
      $primitiveToCheck = (is_string($expectedPrimitive) && $expectedPrimitive !== "")
          ? $expectedPrimitive
          : "fpm-fcgi:posix_kill(SIGKILL)";
      if (!hash_equals($primitiveToCheck, $doc["host_primitive"])) {
          fwrite(STDERR, "host_primitive mismatch: expected {$primitiveToCheck}, receipt has {$doc["host_primitive"]}\n");
          exit(78);
      }
      $expectedTenantRef = getenv("FPM_EXPECTED_TENANT_REF");
      $tenantRefToCheck = (is_string($expectedTenantRef) && $expectedTenantRef !== "") ? $expectedTenantRef : "";
      $lockOverride = getenv("FPM_COMPOSER_LOCK_PATH");
      $composerLockPath = (is_string($lockOverride) && $lockOverride !== "") ? $lockOverride : "/app/composer.lock";
      if ($tenantRefToCheck === "" && is_file($composerLockPath)) {
          $lockDecoded = json_decode((string) file_get_contents($composerLockPath), true);
          if (!is_array($lockDecoded) || !is_array($lockDecoded["packages"] ?? null)) {
              fwrite(STDERR, "Malformed composer.lock at {$composerLockPath}\n");
              exit(78);
          }
          $coreRef = null;
          $laravelRef = null;
          foreach ($lockDecoded["packages"] as $pkg) {
              if (!is_array($pkg)) {
                  continue;
              }
              $pkgName = $pkg["name"] ?? null;
              $pkgVer = is_string($pkg["version"] ?? null) ? $pkg["version"] : "";
              $pkgRef = is_string($pkg["dist"]["reference"] ?? null)
                  ? $pkg["dist"]["reference"]
                  : (is_string($pkg["source"]["reference"] ?? null) ? $pkg["source"]["reference"] : "");
              if ($pkgName === "axiomasoft/tenant") {
                  $coreRef = "axiomasoft/tenant@{$pkgVer}:{$pkgRef}";
              } elseif ($pkgName === "axiomasoft/tenant-laravel") {
                  $laravelRef = "tenant-laravel@{$pkgVer}:{$pkgRef}";
              }
          }
          if ($coreRef === null || $laravelRef === null) {
              fwrite(STDERR, "Missing axiomasoft/tenant packages in {$composerLockPath}\n");
              exit(78);
          }
          $tenantRefToCheck = $coreRef . "+" . $laravelRef;
      }
      if ($tenantRefToCheck !== "" && !hash_equals($tenantRefToCheck, $doc["axiomasoft_tenant_ref"])) {
          fwrite(STDERR, "axiomasoft_tenant_ref mismatch: expected {$tenantRefToCheck}, receipt has {$doc["axiomasoft_tenant_ref"]}\n");
          exit(78);
      }
      $expectedDigest = getenv("FPM_EXPECTED_IMAGE_DIGEST");
      if (is_string($expectedDigest) && $expectedDigest !== "" && !hash_equals($expectedDigest, $doc["image_digest"])) {
          fwrite(STDERR, "image_digest mismatch against FPM_EXPECTED_IMAGE_DIGEST\n");
          exit(78);
      }
    ' "$receipt" "$template"
    export FPM_EFFECTIVE_MAX_REQUESTS="$(php -r 'echo random_int(950, 1050);')"
    ;;
  *)
    echo "Unsupported FPM_POOL_PROFILE=${profile}" >&2
    exit 64
    ;;
esac

if command -v envsubst >/dev/null 2>&1; then
  sed -E 's/\$\{([A-Z0-9_]+):-[^}]*\}/${\1}/g' "$template" \
    | envsubst '${FPM_PID_FILE} ${FPM_ERROR_LOG} ${FPM_LISTEN} ${FPM_MAX_CHILDREN} ${FPM_START_SERVERS} ${FPM_MIN_SPARE_SERVERS} ${FPM_MAX_SPARE_SERVERS} ${FPM_EFFECTIVE_MAX_REQUESTS}' \
    > "$effective_conf"
else
  php -r '
    $raw = (string) file_get_contents($argv[1]);
    $allowed = [
      "FPM_PID_FILE", "FPM_ERROR_LOG", "FPM_LISTEN",
      "FPM_MAX_CHILDREN", "FPM_START_SERVERS", "FPM_MIN_SPARE_SERVERS",
      "FPM_MAX_SPARE_SERVERS", "FPM_EFFECTIVE_MAX_REQUESTS",
    ];
    $rendered = preg_replace_callback("/\\$\\{([A-Z0-9_]+)(?::-[^}]*)?\\}/", static function (array $m) use ($allowed): string {
      if (!in_array($m[1], $allowed, true)) {
        return $m[0];
      }
      $val = getenv($m[1]);
      return $val === false ? "" : $val;
    }, $raw);
    file_put_contents($argv[2], (string) $rendered);
  ' "$template" "$effective_conf"
fi

php-fpm -y "$effective_conf" -tt

if [ "${FPM_ENTRYPOINT_RENDER_ONLY:-0}" = "1" ]; then
  exit 0
fi

exec php-fpm -F -y "$effective_conf"
