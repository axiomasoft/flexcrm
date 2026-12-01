#set page(paper: "a4", margin: 14mm)
#set text(font: "Noto Sans", lang: "ru", size: 9pt)
#let data = json("snapshot.json")

= Универсальный передаточный документ
№ #text(data.number) от #text(data.date) Формат 5.03 · Статус #text(str(data.status))

(2) Продавец: #text(data.seller.name) (2а) Адрес: #text(data.seller.address) (2б) ИНН / КПП: #text(data.seller.inn) / #text(data.seller.kpp) #if data.seller.ogrnip_issued_date != "" [
  ОГРНИП #text(data.seller.ogrn_or_ogrnip) от #text(data.seller.ogrnip_issued_date) ]
#if data.include_row_5b [
  (5б) К счету-фактуре на аванс: #text(if data.advance_invoice_refs == "" { "—" } else { data.advance_invoice_refs }) ]
(6) Покупатель: #text(data.buyer.name) (6а) Адрес: #text(data.buyer.address) (6б) ИНН / КПП: #text(data.buyer.inn) / #text(data.buyer.kpp) (7) Валюта: российский рубль, 643

#table(
  columns: (auto, 1fr, auto, auto, auto, auto, auto, auto),
  table.header([№], [Наименование], [Кол-во], [Цена], [Без НДС], [Ставка], [НДС], [Всего]),
  ..data.rows.map(value => text(value)),
)

*Всего к оплате:* #text(data.total) руб. · *НДС:* #text(data.tax) руб.

Передал: #h(42mm) Принял:
