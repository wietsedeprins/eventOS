allprojects {
    repositories {
        google()
        mavenCentral()
    }
}

val newBuildDir: Directory =
    rootProject.layout.buildDirectory
        .dir("../../build")
        .get()
rootProject.layout.buildDirectory.value(newBuildDir)

subprojects {
    val newSubprojectBuildDir: Directory = newBuildDir.dir(project.name)
    project.layout.buildDirectory.value(newSubprojectBuildDir)
}
subprojects {
    project.evaluationDependsOn(":app")
}

tasks.register<Delete>("clean") {
    delete(rootProject.layout.buildDirectory)
}

// Android lint (AGP 9.3) crashes with a NoSuchMethodError while analyzing the Java sources of
// the Firebase plugins ("Unexpected failure during lint analysis"). Lint still runs for the app
// and every other plugin; only its release analysis of these third-party modules is skipped.
subprojects {
    if (name.startsWith("firebase_")) {
        tasks.matching { it.name.startsWith("lintVital") }.configureEach { enabled = false }
    }
}
