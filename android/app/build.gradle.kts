plugins {
    id("com.android.application") version "8.9.2"
    kotlin("android") version "2.1.21"
    id("org.jetbrains.kotlin.plugin.compose") version "2.1.21"
}
android {
    namespace = "et.lalasms"
    compileSdk = 35
    compileOptions { sourceCompatibility = JavaVersion.VERSION_17; targetCompatibility = JavaVersion.VERSION_17 }
    defaultConfig {
        applicationId = "et.lalasms"
        minSdk = 29
        targetSdk = 35
        versionCode = 11
        versionName = "1.0.1"
        testInstrumentationRunner = "androidx.test.runner.AndroidJUnitRunner"
        buildConfigField("String", "SERVER", "\"https://lalasms-production-adgzce.laravel.cloud\"")
    }
    buildFeatures { compose = true; buildConfig = true }
    buildTypes {
        debug { applicationIdSuffix = ".dev"; buildConfigField("boolean", "TEST_SERVER", "true") }
        // Built unsigned. release.yml signs it with the private LalaSMS key, which is only in GitHub's secrets.
        release {
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"))
            buildConfigField("boolean", "TEST_SERVER", "false")
        }
        // The release app exactly as phones get it, except that it may also talk to the emulator's test server.
        create("trial") {
            initWith(getByName("release"))
            applicationIdSuffix = ".trial"
            signingConfig = signingConfigs.getByName("debug")
            matchingFallbacks += "release"
            buildConfigField("boolean", "TEST_SERVER", "true")
        }
    }
}
dependencyLocking { lockAllConfigurations() }
dependencies {
    implementation("androidx.activity:activity-compose:1.10.1")
    implementation("androidx.compose.material3:material3:1.3.2")
    implementation("androidx.work:work-runtime-ktx:2.10.1")
    testImplementation("junit:junit:4.13.2")
    androidTestImplementation("androidx.test.ext:junit:1.2.1")
    androidTestImplementation("androidx.test:runner:1.6.2")
}
kotlin { compilerOptions { jvmTarget.set(org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17) } }
