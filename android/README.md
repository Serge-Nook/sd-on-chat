# SD-ON Chat для Android

Приложение открывает чат сайта https://sd-on.ru во весь экран (страница `/?sdon_app=1` плагина SD-ON Chat 0.1.6+).

## Вход

- При первом запуске открывается обычная форма входа WordPress сайта, «Запомнить меня» включено.
- После входа WordPress возвращает в чат; cookie сессии хранится в приложении, пароль не сохраняется.
- Выход: «Настройки» в чате → «Выйти».
- Регистрация, «Забыли пароль» и плагины входа сайта работают так же, как в браузере.

## Что умеет

- Ссылки на другие сайты и страницы sd-on.ru вне чата открываются в браузере.
- Вложения: выбор файла или фото, скачивание через «Загрузки».
- Кнопка «Назад» закрывает диалоги, ответ и правку, затем возвращает к списку чатов.
- Экран «Нет связи» с кнопкой «Повторить».

## Сборка

Нужны JDK 17 и Android SDK (platform 35).

```bash
cd android
echo "sdk.dir=/path/to/android-sdk" > local.properties
./gradlew assembleDebug                                 # отладочная сборка для sd-on.ru
./gradlew assembleDebug -PsiteUrl=http://localhost:8080 # другой сайт (http разрешается только для такого адреса)
```

Подписанный релиз:

```bash
SDON_KEYSTORE=/path/sdon-release.jks SDON_KEYSTORE_PASSWORD=... SDON_KEY_ALIAS=sdon ./gradlew assembleRelease
# app/build/outputs/apk/release/app-release.apk
```

Обновления APK должны подписываться тем же ключом, иначе Android не установит их поверх старой версии.
Перед новой сборкой увеличьте `versionCode` и `versionName` в `app/build.gradle.kts`.
