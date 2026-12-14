def onMain() { return env.GIT_BRANCH ==~ /(origin\/)?main/ }

pipeline {
  agent any

  parameters {
    string(name: 'IMAGE_REPOSITORY', defaultValue: 'freshmart/app',
           description: 'Image name, lowercase. For publishing use ghcr.io/<your-github-user>/freshmart')
    booleanParam(name: 'DEPLOY', defaultValue: false,
                 description: 'Publish the image and deploy to Kubernetes (main branch only)')
  }

  environment {
    TAG         = "${env.BUILD_NUMBER}"
    COMPOSE     = "docker compose -p freshmart-ci-${env.BUILD_NUMBER} -f docker-compose.yml -f docker-compose.ci.yml"
    DB_PASSWORD = 'ci-only-password'
  }

  options {
    skipDefaultCheckout(true)
    timeout(time: 30, unit: 'MINUTES')
    disableConcurrentBuilds()
    buildDiscarder(logRotator(numToKeepStr: '10'))
  }

  stages {
    stage('Checkout') {
      steps {
        checkout scm
        sh 'git log -1 --pretty="commit %h: %s"'
      }
    }

    stage('Preflight') {
      steps {
        sh '''
          docker version --format 'docker server {{.Server.Version}}'
          docker compose version
          (semgrep --version && echo "semgrep: local install") || echo "semgrep: not installed, SAST will use the semgrep/semgrep image"
        '''
      }
    }

    stage('Unit Tests') {
      steps {
        sh '''
          mkdir -p build
          docker build --target test -t freshmart-test:$BUILD_NUMBER .
          docker run --name fm-unit-$BUILD_NUMBER freshmart-test:$BUILD_NUMBER \
            vendor/bin/phpunit --testsuite unit --fail-on-skipped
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
          $COMPOSE down --volumes --remove-orphans || true
          $COMPOSE up -d --build --wait db
          $COMPOSE run -T --build --name fm-it-$BUILD_NUMBER test \
            vendor/bin/phpunit --testsuite integration --fail-on-skipped --display-skipped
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
        sh '''
          mkdir -p build
          if command -v semgrep >/dev/null 2>&1; then
            SEMGREP="semgrep"
          else
            SEMGREP="docker run --rm -v jenkins_home:/var/jenkins_home -w $WORKSPACE semgrep/semgrep semgrep"
          fi
          echo "Using: $SEMGREP"
          $SEMGREP --config p/php --metrics=off --disable-version-check \
                   --error --severity ERROR --json -o build/semgrep.json src public
        '''
      }
      post {
        always { archiveArtifacts artifacts: 'build/semgrep.json', allowEmptyArchive: true }
      }
    }

    stage('Build Image') {
      steps {
        sh '''
          docker build --target production \
            --label org.opencontainers.image.revision="$GIT_COMMIT" \
            --label org.opencontainers.image.version="$TAG" \
            -t "$IMAGE_REPOSITORY:$TAG" -t "$IMAGE_REPOSITORY:latest" .
        '''
      }
    }

    stage('Smoke Test') {
      steps {
        sh '''
          docker run --rm "$IMAGE_REPOSITORY:$TAG" php -m | grep -x pdo_pgsql
          docker run -d --name fm-smoke-$BUILD_NUMBER "$IMAGE_REPOSITORY:$TAG"
          for i in $(seq 1 15); do
            if docker exec fm-smoke-$BUILD_NUMBER curl -fs http://localhost/health; then
              echo " <- healthy after $((i*2)) seconds"
              exit 0
            fi
            sleep 2
          done
          echo "Smoke test failed: /health did not answer"
          docker logs fm-smoke-$BUILD_NUMBER --tail 20
          exit 1
        '''
      }
      post {
        always { sh 'docker rm -f fm-smoke-$BUILD_NUMBER || true' }
      }
    }

    stage('Publish Image') {
      when { expression { params.DEPLOY && onMain() } }
      steps {
        withCredentials([usernamePassword(credentialsId: 'freshmart-registry',
                                          usernameVariable: 'REGISTRY_USER',
                                          passwordVariable: 'REGISTRY_PASSWORD')]) {
          sh '''
            case "$IMAGE_REPOSITORY" in
              ghcr.io/*) ;;
              *) echo "IMAGE_REPOSITORY must start with ghcr.io/ to publish"; exit 1 ;;
            esac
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
    success { echo "Build ${env.BUILD_NUMBER} passed all checks: ${params.IMAGE_REPOSITORY}:${env.TAG}" }
    failure { echo 'Pipeline failed; publish and deploy are skipped unless every check passes.' }
    always  {
      sh '''
        docker rmi freshmart-test:$BUILD_NUMBER || true
        docker image prune -f || true
      '''
    }
  }
}