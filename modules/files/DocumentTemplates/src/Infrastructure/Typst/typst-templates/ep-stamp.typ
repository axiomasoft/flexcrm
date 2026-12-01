#set text(font: "Noto Sans", lang: "ru", size: 9pt)
#let signer = json("snapshot.json").at("signer")
#block(stroke: 0.6pt, inset: 5pt)[
  *ДОКУМЕНТ ПОДПИСАН ЭЛЕКТРОННОЙ ПОДПИСЬЮ* \
  Сертификат: #text(str(signer.at("certificate"))) \
  Владелец: #text(str(signer.at("name"))) \
  Действителен: #text(str(signer.at("valid_from"))) — #text(str(signer.at("valid_until")))
]
