def onMain() { return env.GIT_BRANCH ==~ /(origin\/)?main/ }

pipeline {
  agent any

  parameters {
    string(name: 'IMAGE_REPOSITORY', defaultValue: 'ghcr.io/OWNER/freshmart',
           description: 'Registry image repository (lowercase, replace OWNER)')
    booleanParam(name: 'DEPLOY', defaultValue: true,
                 description: 'Publish the image and deploy (main branch only)')
  }

  environment {
    TAG         = "${env.BUILD_NUMBER}"
    COMPOSE     = "docker compose -p freshmart-ci-${env.BUILD_NUMBER} -f docker-compose.yml -f docker-compose.ci.yml"
    DB_PASSWORD = 'ci-only-password'
  }

  options {
    timestamps()
    timeout(time: 30, unit: 'MINUTES')
    disableConcurrentBuilds()
    buildDiscarder(logRotator(numToKeepStr: '10'))
  }

  stages {
    stage('Checkout') {
      steps { checkout scm }
    }

    stage('Unit Tests') {
      steps {
        sh '''
          mkdir -p build
          docker build --target test -t freshmart-test:$BUILD_NUMBER .
          docker run --name fm-unit-$BUILD_NUMBER freshmart-test:$BUILD_NUMBER vendor/bin/phpunit --testsuite unit
        '''
      }
      post {
        always {
          sh '''
            docker cp fm-unit-$BUILD_NUMBER:/var/www/html/build/junit.xml build/junit-unit.xml || true
            docker rm -f fm-unit-$BUILD_NUMBER || true
          '''
          junit allowEmptyResults: true, testResults: 'build/junit-unit.xml'
        }
      }
    }

    stage('Integration Tests') {
      steps {
        sh '''
          mkdir -p build
          $COMPOSE up -d --build --wait db
          $COMPOSE run -T --build --name fm-it-$BUILD_NUMBER test vendor/bin/phpunit --testsuite integration
        '''
      }
      post {
        always {
          sh '''
            docker cp fm-it-$BUILD_NUMBER:/var/www/html/build/junit.xml build/junit-integration.xml || true
            docker rm -f fm-it-$BUILD_NUMBER || true
            $COMPOSE down --volumes --remove-orphans || true
          '''
          junit allowEmptyResults: true, testResults: 'build/junit-integration.xml'
        }
      }
    }

    stage('SAST') {
      steps {
        sh 'semgrep --config p/php --metrics=off --error --severity ERROR src public'
      }
    }

    stage('Build Image') {
      steps {
        sh 'docker build --target production -t "$IMAGE_REPOSITORY:$TAG" -t "$IMAGE_REPOSITORY:latest" .'
      }
    }

    stage('Publish Image') {
      when { expression { params.DEPLOY && onMain() } }
      steps {
        withCredentials([usernamePassword(credentialsId: 'freshmart-registry',
                                          usernameVariable: 'REGISTRY_USER',
                                          passwordVariable: 'REGISTRY_PASSWORD')]) {
          sh '''
            echo "$REGISTRY_PASSWORD" | docker login ghcr.io --username "$REGISTRY_USER" --password-stdin
            docker push "$IMAGE_REPOSITORY:$TAG"
            docker push "$IMAGE_REPOSITORY:latest"
            docker logout ghcr.io
          '''
        }
      }
    }

    stage('Deploy') {
      when { expression { params.DEPLOY && onMain() } }
      steps {
        withCredentials([
          file(credentialsId: 'freshmart-kubeconfig', variable: 'KUBECONFIG'),
          string(credentialsId: 'freshmart-db-password', variable: 'APP_DB_PASSWORD')
        ]) {
          sh '''
            helm upgrade --install freshmart helm/freshmart \
              --namespace freshmart --create-namespace \
              --wait --atomic --timeout 5m \
              --set-string image.repository="$IMAGE_REPOSITORY" \
              --set-string image.tag="$TAG" \
              --set-string db.password="$APP_DB_PASSWORD"
          '''
        }
      }
    }
  }

  post {
    success { echo "Build ${env.BUILD_NUMBER} passed all checks" }
    failure { echo 'Pipeline failed; publish and deploy are skipped unless every check passes.' }
    always  { sh 'docker image prune -f || true' }
  }
}