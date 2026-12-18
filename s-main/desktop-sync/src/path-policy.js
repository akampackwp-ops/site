const DEFAULT_EXCLUDE_PATTERNS = Object.freeze([
  '**/.git/**',
  '**/node_modules/**',
  '**/.DS_Store',
  '**/Thumbs.db',
  '**/*.log',
  '**/cache/**',
  '**/tmp/**',
  '**/temp/**',
  '**/backups/**',
  '**/backup/**',
  '**/.sync-runtime/**',
  '**/*.sync-tmp-*',
  '**/*.sync-pull-*.tmp'
]);

const DEFAULT_PROTECTED_PATTERNS = Object.freeze([
  '**/.env',
  '**/.env.*',
  '**/secrets/**',
  '**/private/**',
  '**/*.pem',
  '**/*.key',
  '**/id_rsa*',
  '**/id_ed25519*',
  '**/*credential*',
  '**/*secret*'
]);

function normalizePatterns(value, label) {
  if (value === undefined || value === null) return [];
  if (!Array.isArray(value) || value.length > 300) {
    throw new Error(`فهرست «${label}» معتبر نیست یا بیش از ۳۰۰ الگو دارد.`);
  }
  const unique = new Set();
  for (const raw of value) {
    if (typeof raw !== 'string' || raw.length > 200) {
      throw new Error(`یکی از الگوهای «${label}» معتبر نیست.`);
    }
    const pattern = raw.trim().replace(/\\/g, '/').replace(/^\.\//, '');
    if (!pattern) continue;
    if (pattern.startsWith('/') || /^[a-zA-Z]:/.test(pattern) ||
        /[\u0000-\u001f]/.test(pattern) ||
        pattern.split('/').some(part => part === '..' || part === '.')) {
      throw new Error(`الگوی «${pattern}» باید مسیر نسبی امن باشد و نباید شامل پیمایش والد باشد.`);
    }
    if (pattern.includes('!') || pattern.includes('[') || pattern.includes(']')) {
      throw new Error(`الگوی «${pattern}» از نویسه پشتیبانی‌نشده استفاده می‌کند.`);
    }
    unique.add(pattern.replace(/\/{2,}/g, '/'));
  }
  return [...unique];
}

function normalizePathPolicy(input = {}) {
  const excludePatterns = normalizePatterns(input.excludePatterns, 'موارد مستثنا');
  const protectedPatterns = normalizePatterns(input.protectedPatterns, 'مسیرهای محافظت‌شده');
  return {
    excludePatterns: [...new Set(excludePatterns)],
    protectedPatterns: [...new Set(protectedPatterns)]
  };
}

function globToRegExp(pattern) {
  let source = '^';
  for (let i = 0; i < pattern.length; i++) {
    const char = pattern[i];
    if (char === '*' && pattern[i + 1] === '*') {
      i++;
      if (pattern[i + 1] === '/') {
        i++;
        source += '(?:.*/)?';
      } else {
        source += '.*';
      }
    } else if (char === '*') {
      source += '[^/]*';
    } else if (char === '?') {
      source += '[^/]';
    } else {
      source += char.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    }
  }
  return new RegExp(source + '$', 'i');
}

function matchesAny(relativePath, patterns) {
  const rawPath = String(relativePath || '').replace(/\\/g, '/');
  if (rawPath.startsWith('/') || /^[a-zA-Z]:/.test(rawPath)) {
    throw new Error('مسیر مطلق برای بررسی policy مجاز نیست.');
  }
  const normalizedPath = rawPath;
  if (!normalizedPath || normalizedPath.split('/').some(part => part === '..' || part === '.')) {
    throw new Error('مسیر نسبی برای بررسی policy معتبر نیست.');
  }
  return patterns.some(pattern => globToRegExp(pattern).test(normalizedPath));
}

function getEffectivePolicy(input = {}) {
  const custom = normalizePathPolicy(input);
  return {
    excludePatterns: [...DEFAULT_EXCLUDE_PATTERNS, ...custom.excludePatterns],
    protectedPatterns: [...DEFAULT_PROTECTED_PATTERNS, ...custom.protectedPatterns]
  };
}

function isExcluded(relativePath, policy = {}) {
  return matchesAny(relativePath, getEffectivePolicy(policy).excludePatterns);
}

function isProtected(relativePath, policy = {}) {
  return matchesAny(relativePath, getEffectivePolicy(policy).protectedPatterns);
}

function getPathDisposition(relativePath, policy = {}) {
  if (isExcluded(relativePath, policy)) return 'excluded';
  if (isProtected(relativePath, policy)) return 'protected';
  return 'managed';
}

module.exports = {
  DEFAULT_EXCLUDE_PATTERNS,
  DEFAULT_PROTECTED_PATTERNS,
  normalizePatterns,
  normalizePathPolicy,
  getEffectivePolicy,
  isExcluded,
  isProtected,
  getPathDisposition
};
