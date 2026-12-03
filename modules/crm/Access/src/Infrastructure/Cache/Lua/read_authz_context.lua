-- 1-RTT read-only Lua script for Redis Cluster EVALSHA_RO in hash-tag {authz:<accountId>} (ADR-N16, S05 §2.2).
-- KEYS[1]: {authz:<accountId>}:epochs
-- ARGV[1]: accountId
-- ARGV[2]: companyId
-- ARGV[3]: actorId
-- ARGV[4]: activeRoleId

local epochsKey = KEYS[1]
local accountId = ARGV[1]
local companyId = ARGV[2]
local actorId = ARGV[3]
local activeRoleId = ARGV[4]

local vals = redis.call(
    'HMGET',
    epochsKey,
    'pol',
    'cat',
    'rev:' .. actorId,
    'rol:' .. actorId,
    'seat:' .. actorId
)

local pol = vals[1]
local cat = vals[2]
local rev = vals[3]
local rol = vals[4]
local seat = vals[5]

if not pol or not cat or not rev or not rol or not seat then
    return {'CACHE_MISS'}
end

local ctxKey = '{authz:' .. accountId .. '}:ctx:'
    .. companyId .. ':'
    .. actorId .. ':'
    .. activeRoleId .. ':'
    .. rev .. ':'
    .. pol .. ':'
    .. rol .. ':'
    .. seat

local token = redis.call('GET', ctxKey)
if not token then
    return {'CACHE_MISS', tostring(rev), tostring(pol), tostring(rol), tostring(seat), tostring(cat)}
end

return {'HIT', tostring(rev), tostring(pol), tostring(rol), tostring(seat), tostring(cat), token}
