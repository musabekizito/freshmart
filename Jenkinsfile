pipeline {
  agent any
  parameters {
    string(name: 'IMAGE_REPOSITORY', defaultValue: 'ghcr.io/OWNER/freshmart', description: 'Container registry image repository')
  }
  environment {
    TAG = "${env.BUILD_NUMBER}"
    CI_PROJECT = "freshmart-ci-${env.BUILD_NUMBER}"
    DB_PASSWORD = 'ci-only-password'
  }
  options {
    timestamps()
    timeout(time: 30, unit: 'MINUTES')
    disableConcurrentBuilds()
  }
  stages {
    stage('Checkout') {
      steps { checkout scm }
    }
    stage('Unit Tests') {
      steps {
        sh 'docker build --target test -t freshmart-test:$BUILD_NUMBER .'
        sh 'docker run --rm freshmart-test:$BUILD_NUMBER vendor/bin/phpunit --testsuite unit'
      }
    }
    stage('Integration Tests') {
      steps {
        sh 'docker compose -p "$CI_PROJECT" up -d db'
        sh 'docker compose -p "$CI_PROJECT" --profile test run --rm test vendor/bin/phpunit --testsuite integration'
      }
      post {
        always {
          sh 'docker compose -p "$CI_PROJECT" down --volumes --remove-orphans'
        }
      }
    }
    stage('SAST') {
      steps { sh 'semgrep --config auto --error --severity ERROR src public' }
    }
    stage('Build Image') {
      steps {
        sh 'docker build --target production -t "$IMAGE_REPOSITORY:$TAG" .'
      }
    }
    stage('Publish Image') {
      when { branch 'main' }
      steps {
        withCredentials([usernamePassword(credentialsId: 'freshmart-registry', usernameVariable: 'REGISTRY_USER', passwordVariable: 'REGISTRY_PASSWORD')]) {
          sh 'echo "$REGISTRY_PASSWORD" | docker login ghcr.io --username "$REGISTRY_USER" --password-stdin'
          sh 'docker push "$IMAGE_REPOSITORY:$TAG"'
        }
      }
    }
    stage('Deploy') {
      when { branch 'main' }
      steps {
        withCredentials([file(credentialsId: 'freshmart-kubeconfig', variable: 'KUBECONFIG')]) {
          sh 'helm upgrade --install freshmart helm/freshmart --namespace freshmart --create-namespace --wait --atomic --timeout 5m --set-string image.repository="$IMAGE_REPOSITORY" --set-string image.tag="$TAG"'
        }
      }
    }
  }
  post {
    failure { echo 'Pipeline failed; deployment is skipped unless all checks pass.' }
  }
}
