plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
    id("com.google.gms.google-services")
}

val siteUrl = (project.findProperty("siteUrl") as String?) ?: "https://sd-on.ru"
val keystore: String? = System.getenv("SDON_KEYSTORE")

android {
    namespace = "ru.sdon.chat"
    compileSdk = 35

    defaultConfig {
        applicationId = "ru.sdonchat"
        minSdk = 24
        targetSdk = 35
        versionCode = 6
        versionName = "1.1.0"
        buildConfigField("String", "SITE_URL", "\"$siteUrl\"")
        manifestPlaceholders["cleartext"] = siteUrl.startsWith("http://").toString()
    }

    buildFeatures {
        buildConfig = true
    }

    signingConfigs {
        create("release") {
            if (keystore != null) {
                storeFile = file(keystore)
                storePassword = System.getenv("SDON_KEYSTORE_PASSWORD")
                keyAlias = System.getenv("SDON_KEY_ALIAS") ?: "sdon"
                keyPassword = System.getenv("SDON_KEY_PASSWORD") ?: System.getenv("SDON_KEYSTORE_PASSWORD")
            }
        }
    }

    buildTypes {
        release {
            isMinifyEnabled = false
            if (keystore != null) {
                signingConfig = signingConfigs.getByName("release")
            }
        }
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    kotlinOptions {
        jvmTarget = "17"
    }
}

dependencies {
    implementation(platform("com.google.firebase:firebase-bom:33.7.0"))
    implementation("com.google.firebase:firebase-messaging")
}
