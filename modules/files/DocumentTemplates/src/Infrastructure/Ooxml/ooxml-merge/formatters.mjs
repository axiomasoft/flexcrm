const units = ['ноль', 'один', 'два', 'три', 'четыре', 'пять', 'шесть', 'семь', 'восемь', 'девять']
const teens = ['десять', 'одиннадцать', 'двенадцать', 'тринадцать', 'четырнадцать', 'пятнадцать',
  'шестнадцать', 'семнадцать', 'восемнадцать', 'девятнадцать']
const tens = ['', '', 'двадцать', 'тридцать', 'сорок', 'пятьдесят', 'шестьдесят', 'семьдесят', 'восемьдесят', 'девяносто']
const hundreds = ['', 'сто', 'двести', 'триста', 'четыреста', 'пятьсот', 'шестьсот', 'семьсот', 'восемьсот', 'девятьсот']
const groups = [[], ['тысяча', 'тысячи', 'тысяч'], ['миллион', 'миллиона', 'миллионов'],
  ['миллиард', 'миллиарда', 'миллиардов'], ['триллион', 'триллиона', 'триллионов']]

function exact(value, fractions) {
  if (typeof value !== 'string' && !Number.isSafeInteger(value)) throw new Error('Invalid exact number')
  const match = /^(?<sign>-?)(?<whole>0|[1-9][0-9]{0,14})(?:\.(?<fraction>[0-9]{1,2}))?$/.exec(String(value))
  if (!match || (!fractions && match.groups.fraction)) throw new Error('Invalid exact number')
  return match.groups
}

export function money(value) {
  const {sign, whole, fraction = ''} = exact(value, true)
  const grouped = whole.replace(/\B(?=(?:[0-9]{3})+(?![0-9]))/g, '\u00a0')
  return `${sign}${grouped},${fraction.padEnd(2, '0')} ₽`
}

export function words(value) {
  const {sign, whole} = exact(value, false)
  if (whole === '0') return units[0]
  const result = []
  for (let end = whole.length, i = 0; end > 0; end -= 3, i++) {
    const n = Number(whole.slice(Math.max(0, end - 3), end))
    if (n === 0) continue
    const remainder = n % 100
    const last = n % 10
    const triplet = [hundreds[Math.floor(n / 100)]]
    if (remainder >= 10 && remainder <= 19) {
      triplet.push(teens[remainder - 10])
    } else {
      triplet.push(tens[Math.floor(remainder / 10)])
      if (last !== 0) triplet.push(i === 1 && last <= 2 ? ['', 'одна', 'две'][last] : units[last])
    }
    if (i > 0) {
      const ending = remainder >= 11 && remainder <= 14 ? 2 : last === 1 ? 0 : last >= 2 && last <= 4 ? 1 : 2
      triplet.push(groups[i][ending])
    }
    result.unshift(...triplet.filter(Boolean))
  }
  if (sign) result.unshift('минус')
  return result.join(' ')
}

export function date(value) {
  if (typeof value !== 'string' || !/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/.test(value)) throw new Error('Invalid date')
  const parsed = new Date(`${value}T00:00:00Z`)
  if (Number.isNaN(parsed.getTime()) || parsed.toISOString().slice(0, 10) !== value) throw new Error('Invalid date')
  return value.split('-').reverse().join('.')
}

export function stamp(value) {
  const own = (key) => value && typeof value === 'object' && Object.hasOwn(value, key) && typeof value[key] === 'string'
  if (!own('name') || !own('certificate') || !own('valid_from') || !own('valid_until')) throw new Error('Invalid EP stamp')
  return `ДОКУМЕНТ ПОДПИСАН ЭЛЕКТРОННОЙ ПОДПИСЬЮ · Сертификат: ${value.certificate} · Владелец: ${value.name} · Действителен: ${date(value.valid_from)} — ${date(value.valid_until)}`
}
