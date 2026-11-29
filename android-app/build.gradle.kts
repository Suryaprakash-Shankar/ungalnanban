plugins {
    alias(libs.plugins.android.application) apply false
    alias(libs.plugins.jetbrains.kotlin.android) apply false
    alias(libs.plugins.google.devtools.ksp) apply false
}

// Redirect Gradle build outputs outside OneDrive to prevent Windows/OneDrive file-locking errors
allprojects {
    layout.buildDirectory.set(
        file("${System.getProperty("user.home")}/.ungalin-nanban-build/${project.name}")
    )
}
