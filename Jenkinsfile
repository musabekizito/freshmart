pipeline {
  agent any

  parameters {
    string(
      name: 'IMAGE_REPOSITORY',
      defaultValue: 'ghcr.io/musabekizito/freshmart',
      description: 'Image name. For publishing use ghcr.io/<your-github-user>/freshmart'
    )
  }

  environment {
    IMAGE       = "${params.IMAGE_REPOSITORY ?: 'ghcr.io/musabekizito/freshmart'}"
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
        script {
          def scmVars = checkout scm
          env.GIT_SHA = scmVars.GIT_COMMIT
          env.BRANCH_NAME_CI = scmVars.GIT_BRANCH
        }

        sh '''
          echo "Branch: $BRANCH_NAME_CI"
          echo "Commit: $GIT_SHA"
          git log -1 --pretty="commit %h: %s"
        '''
      }
    }

    stage('Preflight') {
      steps {
        sh '''
          set -e

          echo "Checking build environment..."

          docker version --format 'Docker server {{.Server.Version}}'
          docker compose version
          php --version || true
          composer --version
          docker info >/dev/null

          if command -v semgrep >/dev/null 2>&1; then
            semgrep --version
            echo "Semgrep: local installation"
          else
            echo "Semgrep: Docker fallback will be used"
          fi
        '''
      }
    }

    stage('Dependency Audit') {
      steps {
        sh '''
          set -e

          echo "Checking PHP dependencies..."

          composer validate --no-check-publish
          composer audit --locked
        '''
      }
    }

    stage('Unit Tests') {
      steps {
        sh '''
          set -e

          mkdir -p build

          docker build --target test \
            -t freshmart-test:$BUILD_NUMBER .

          docker run \
            --name fm-unit-$BUILD_NUMBER \
            freshmart-test:$BUILD_NUMBER \
            vendor/bin/phpunit --testsuite unit --fail-on-skipped
        '''
      }

      post {
        always {
          sh '''
            docker cp fm-unit-$BUILD_NUMBER:/var/www/html/build/junit.xml \
              build/junit-unit.xml || true

            docker rm -f fm-unit-$BUILD_NUMBER || true
          '''

          junit allowEmptyResults: true,
                testResults: 'build/junit-unit.xml'
        }
      }
    }

    stage('Integration Tests') {
      steps {
        sh '''
          set -e

          mkdir -p build

          $COMPOSE down --volumes --remove-orphans || true

          $COMPOSE build db test

          $COMPOSE up -d --wait db

          echo "Waiting for PostgreSQL..."

          READY=false

          for i in $(seq 1 30); do
            if $COMPOSE exec -T db \
              pg_isready -h 127.0.0.1 -U freshmart -d freshmart_db; then
              READY=true
              break
            fi

            sleep 2
          done

          if [ "$READY" != "true" ]; then
            echo "PostgreSQL failed to become ready"
            $COMPOSE logs db
            exit 1
          fi

          $COMPOSE exec -T db \
            psql -h 127.0.0.1 -U freshmart -d freshmart_db \
            -c "SELECT COUNT(*) AS products FROM products"

          $COMPOSE run -T --no-deps \
            --name fm-it-$BUILD_NUMBER test \
            vendor/bin/phpunit --testsuite integration \
            --fail-on-skipped --display-skipped
        '''
      }

      post {
        always {
          sh '''
            docker cp fm-it-$BUILD_NUMBER:/var/www/html/build/junit.xml \
              build/junit-integration.xml || true

            docker rm -f fm-it-$BUILD_NUMBER || true

            $COMPOSE down --volumes --remove-orphans || true
          '''

          junit allowEmptyResults: true,
                testResults: 'build/junit-integration.xml'
        }
      }
    }

    stage('SAST') {
      steps {
        sh '''
          set -e

          mkdir -p build

          echo "Starting FreshMart PHP security scan..."

          if command -v semgrep >/dev/null 2>&1; then
            semgrep \
              --config p/php \
              --metrics=off \
              --disable-version-check \
              --error \
              --severity ERROR \
              --json \
              -o build/semgrep.json \
              src public
          else
            docker run --rm \
              -v "$PWD:/src" \
              -w /src \
              semgrep/semgrep:latest \
              --config p/php \
              --metrics=off \
              --disable-version-check \
              --error \
              --severity ERROR \
              --json \
              -o build/semgrep.json \
              src public
          fi

          echo "SAST scan completed successfully."
        '''
      }

      post {
        always {
          archiveArtifacts artifacts: 'build/semgrep.json',
                           allowEmptyArchive: true
        }
      }
    }

    stage('Validate Helm Chart') {
      when {
        expression {
          fileExists('helm/freshmart/Chart.yaml')
        }
      }

      steps {
        sh '''
          set -e

          echo "Validating FreshMart Helm chart..."

          helm version
          helm lint helm/freshmart

          helm template freshmart helm/freshmart \
            --namespace freshmart \
            --set-string db.password=test-password \
            --set-string db.adminSetupKey=test-admin-key

          echo "Helm chart validation successful."
        '''
      }
    }

    stage('Build Image') {
      steps {
        sh '''
          set -e

          echo "Building $IMAGE:$TAG from commit $GIT_SHA"

          docker build --target production \
            --label org.opencontainers.image.revision="$GIT_SHA" \
            --label org.opencontainers.image.version="$TAG" \
            -t "$IMAGE:$TAG" \
            -t "$IMAGE:latest" .
        '''
      }
    }

    stage('Smoke Test') {
      steps {
        sh '''
          set -e

          echo "Checking PostgreSQL PHP extension..."

          docker run --rm "$IMAGE:$TAG" php -m | grep -x pdo_pgsql

          echo "Starting application smoke test..."

          docker run -d \
            --name fm-smoke-$BUILD_NUMBER \
            "$IMAGE:$TAG"

          for i in $(seq 1 15); do
            if docker exec fm-smoke-$BUILD_NUMBER \
              curl -fs http://localhost/health; then
              echo "Application is healthy."
              exit 0
            fi

            sleep 2
          done

          echo "Smoke test failed: /health did not respond."
          docker logs fm-smoke-$BUILD_NUMBER --tail 20
          exit 1
        '''
      }

      post {
        always {
          sh 'docker rm -f fm-smoke-$BUILD_NUMBER || true'
        }
      }
    }

    stage('Publish Image') {
      when {
        expression {
          (env.BRANCH_NAME_CI ?: '').tokenize('/').last() == 'main'
        }
      }

      steps {
        withCredentials([
          usernamePassword(
            credentialsId: 'freshmart-registry',
            usernameVariable: 'REGISTRY_USER',
            passwordVariable: 'REGISTRY_PASSWORD'
          )
        ]) {
          sh '''
            set -eu

            case "$IMAGE" in
              ghcr.io/*) ;;
              *)
                echo "IMAGE_REPOSITORY must start with ghcr.io/"
                exit 1
                ;;
            esac

            echo "Logging in to GitHub Container Registry..."

            # Do not print the registry password in the Jenkins console.
            set +x
            printf '%s' "$REGISTRY_PASSWORD" | docker login ghcr.io \
              --username "$REGISTRY_USER" \
              --password-stdin
            set -x

            # Retry an individual tag push because registry uploads can
            # occasionally time out while waiting for GHCR response headers.
            push_with_retry() {
              image_ref="$1"
              attempt=1
              max_attempts=3

              while [ "$attempt" -le "$max_attempts" ]; do
                echo "Pushing $image_ref (attempt $attempt/$max_attempts)..."

                if docker push "$image_ref"; then
                  echo "Successfully pushed $image_ref"
                  return 0
                fi

                echo "Push attempt $attempt failed for $image_ref."

                if [ "$attempt" -lt "$max_attempts" ]; then
                  echo "Waiting 30 seconds before retrying..."
                  sleep 30
                fi

                attempt=$((attempt + 1))
              done

              echo "ERROR: Failed to push $image_ref after $max_attempts attempts."
              return 1
            }

            # Always attempt logout, including when a push fails.
            trap 'docker logout ghcr.io >/dev/null 2>&1 || true' EXIT

            push_with_retry "$IMAGE:$TAG"
            push_with_retry "$IMAGE:latest"

            echo "Both FreshMart image tags were published successfully."
          '''
        }
      }
    }

    stage('Deploy') {
      when {
        expression {
          (env.BRANCH_NAME_CI ?: '').tokenize('/').last() == 'main'
        }
      }

      steps {
        withCredentials([
          file(
            credentialsId: 'freshmart-kubeconfig',
            variable: 'KUBECONFIG'
          ),
          string(
            credentialsId: 'freshmart-db-password',
            variable: 'APP_DB_PASSWORD'
          ),
          string(
            credentialsId: 'freshmart-admin-setup-key',
            variable: 'ADMIN_SETUP_KEY'
          ),
          usernamePassword(
            credentialsId: 'freshmart-registry',
            usernameVariable: 'REGISTRY_USER',
            passwordVariable: 'REGISTRY_PASSWORD'
          )
        ]) {
          sh '''
            set -e

            echo "Checking Kubernetes connection..."

            kubectl config current-context
            kubectl get nodes --request-timeout=15s

            echo "Configuring GHCR image pull credentials..."

            kubectl create secret docker-registry freshmart-ghcr \
              --docker-server=ghcr.io \
              --docker-username="$REGISTRY_USER" \
              --docker-password="$REGISTRY_PASSWORD" \
              --namespace=freshmart \
              --dry-run=client -o yaml | kubectl apply -f -

            echo "Deploying FreshMart to Kubernetes..."

            helm upgrade --install freshmart helm/freshmart \
              --namespace freshmart \
              --create-namespace \
              --wait \
              --atomic \
              --timeout 5m \
              --set-string image.repository="$IMAGE" \
              --set-string image.tag="$TAG" \
              --set-string db.password="$APP_DB_PASSWORD" \
              --set-string db.adminSetupKey="$ADMIN_SETUP_KEY"

            echo "Checking deployment status..."

            kubectl get pods -n freshmart
            kubectl get services -n freshmart

            echo "FreshMart deployment completed."
          '''
        }
      }
    }
  }

  post {
    success {
      echo "Build ${env.BUILD_NUMBER} passed all checks: ${env.IMAGE}:${env.TAG}"
    }

    failure {
      echo 'Pipeline failed. Publishing and deployment will not proceed after a failed check.'
    }

    always {
      sh '''
        docker rm -f fm-unit-$BUILD_NUMBER || true
        docker rm -f fm-it-$BUILD_NUMBER || true
        docker rm -f fm-smoke-$BUILD_NUMBER || true

        $COMPOSE down --volumes --remove-orphans || true

        docker rmi freshmart-test:$BUILD_NUMBER || true

        docker image prune -f || true
      '''
    }
  }
}
