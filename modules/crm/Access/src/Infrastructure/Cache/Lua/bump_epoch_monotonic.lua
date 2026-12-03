-- Monotonic MAX(old, new) post-commit epoch updater in hash-tag {authz:<accountId>} (ADR-N16, S05 §2.2).
-- Strictly O(1): zero KEYS, zero SCAN, zero DEL storms.
-- KEYS[1]: {authz:<accountId>}:epochs
-- ARGV[1]: field name ('pol', 'rev:<actorId>', 'rol:<actorId>', 'seat:<actorId>')
-- ARGV[2]: proposed positive integer epoch
-- ARGV[3]: optional 16-hex catalog hash (written when ARGV[1] == 'pol' and ARGV[3] ~= '')

local epochsKey = KEYS[1]
local field = ARGV[1]
local proposed = tonumber(ARGV[2])
local catalogHash = ARGV[3]

if not proposed or proposed < 1 then
    return redis.error_reply('ERR proposed epoch must be a positive integer')
end

local currentRaw = redis.call('HGET', epochsKey, field)
local current = tonumber(currentRaw) or 0
local effective = current

if proposed > current then
    redis.call('HSET', epochsKey, field, tostring(proposed))
    effective = proposed
end

if field == 'pol' and catalogHash and catalogHash ~= '' then
    if proposed >= current then
        redis.call('HSET', epochsKey, 'cat', catalogHash)
    end
end

return effective
